"""Tests for the local Cohere Transcribe 2 ASR & NLP sidecar."""

from __future__ import annotations

from pathlib import Path

from fastapi.testclient import TestClient

from cohere_asr.languages import COHERE_LANGUAGES, is_supported_language, to_cohere_language
from cohere_asr.server import create_app
from cohere_asr.transcriber import CohereTranscriberService


def _client(tmp_path: Path, auth_token: str = "") -> TestClient:
    service = CohereTranscriberService(
        model_variant="cohere-transcribe-2.0-nano",
        requested_backend="mock",
        allowed_audio_root=str(tmp_path),
    )
    return TestClient(create_app(service=service, auth_token=auth_token))


def test_health_reports_loaded_model_and_14_languages(tmp_path: Path) -> None:
    client = _client(tmp_path)
    resp = client.get("/health")
    assert resp.status_code == 200
    data = resp.json()
    assert data["ok"] is True
    assert data["loaded"] is True
    assert data["model"] == "cohere-transcribe-2.0-nano"
    assert len(data["languages"]) == 14
    assert set(data["languages"]) == set(COHERE_LANGUAGES.keys())


def test_language_mapping_enforces_14_native_languages() -> None:
    assert is_supported_language("auto") is True
    assert is_supported_language("jpn") is True
    assert is_supported_language("cmn") is True
    assert is_supported_language("pan") is False
    assert is_supported_language("rus") is False
    assert to_cohere_language("jpn") == "ja"
    assert to_cohere_language("auto") is None


def test_transcribe_enforces_audio_root_confinement_and_slice_limit(tmp_path: Path) -> None:
    outside = tmp_path.parent / "outside-secret.m4a"
    outside.write_bytes(b"fake-audio")
    inside = tmp_path / "run-1" / "audio.m4a"
    inside.parent.mkdir(parents=True)
    inside.write_bytes(b"fake-audio")

    client = _client(tmp_path)
    try:
        # Outside allowed root -> 403
        bad = client.post("/v1/transcribe", json={"audio_path": str(outside), "language": "jpn"})
        assert bad.status_code == 403

        # Slice > 35s -> 422
        too_long = client.post(
            "/v1/transcribe",
            json={"audio_path": str(inside), "language": "jpn", "start_seconds": 0.0, "end_seconds": 40.0},
        )
        assert too_long.status_code == 422

        # Valid slice -> 200 with 10ms word timestamps
        ok = client.post(
            "/v1/transcribe",
            json={"audio_path": str(inside), "language": "jpn", "start_seconds": 0.0, "end_seconds": 6.0},
        )
        assert ok.status_code == 200
        payload = ok.json()
        assert payload["language_code"] == "jpn"
        assert len(payload["words"]) >= 1
        assert payload["words"][0]["type"] == "word"
        assert payload["words"][0]["end"] > payload["words"][0]["start"]
    finally:
        outside.unlink(missing_ok=True)


def test_bearer_token_and_batch_and_nlp_prepare(tmp_path: Path) -> None:
    audio = tmp_path / "sample.m4a"
    audio.write_bytes(b"fake-audio")
    client = _client(tmp_path, auth_token="secret-loopback-token")

    assert client.post("/v1/transcribe", json={"audio_path": str(audio), "language": "eng"}).status_code == 401

    headers = {"Authorization": "Bearer secret-loopback-token"}
    batch = client.post(
        "/v1/transcribe-batch",
        headers=headers,
        json={
            "audio_path": str(audio),
            "language": "spa",
            "slices": [
                {"chunk_index": 0, "start_seconds": 0.0, "end_seconds": 6.0},
                {"chunk_index": 1, "start_seconds": 4.5, "end_seconds": 25.0},
            ],
        },
    )
    assert batch.status_code == 200
    assert [row["chunk_index"] for row in batch.json()["results"]] == [0, 1]

    nlp = client.post(
        "/v1/nlp/prepare",
        headers=headers,
        json={
            "source_language": "eng",
            "include_romanization": False,
            "cues": [{"cueId": "cue-0001", "index": 0, "sourceText": "Hello, world!"}],
        },
    )
    assert nlp.status_code == 200
    assert [t["text"] for t in nlp.json()["cues"][0]["tokens"]] == ["Hello", "world"]


def test_auth_handles_non_ascii_header_and_slice_bounds_without_start(tmp_path: Path) -> None:
    audio = tmp_path / "Sample.m4a"
    audio.write_bytes(b"fake-audio")
    client = _client(tmp_path, auth_token="secret-token")

    # Non-ASCII bearer token (e.g., latin-1 decoded HTTP header) must return 401 rather than 500 TypeError.
    bad_auth = client.post(
        "/v1/transcribe",
        headers=[(b"authorization", b"Bearer caf\xc3\xa9")],
        json={"audio_path": str(audio), "language": "eng"},
    )
    assert bad_auth.status_code == 401

    # Omitted start_seconds with end_seconds > 35s must still enforce MAX_CHUNK_SECONDS.
    headers = {"Authorization": "Bearer secret-token"}
    too_long = client.post(
        "/v1/transcribe",
        headers=headers,
        json={"audio_path": str(audio), "language": "eng", "end_seconds": 120.0},
    )
    assert too_long.status_code == 422

    # Case-variant path on Windows / case-insensitive roots still resolves inside allowed_audio_root.
    case_variant = str(audio).replace(str(tmp_path), str(tmp_path).upper(), 1) if str(tmp_path)[0].isalpha() else str(audio)
    ok = client.post(
        "/v1/transcribe",
        headers=headers,
        json={"audio_path": case_variant, "language": "eng", "end_seconds": 5.0},
    )
    assert ok.status_code == 200


def test_upload_endpoint_and_normalize_cohere_output(tmp_path: Path, monkeypatch) -> None:
    from cohere_asr import server as server_mod
    from cohere_asr.transcriber import OnnxCohereBackend, normalize_cohere_output

    client = _client(tmp_path)
    resp = client.post(
        "/v1/transcribe/upload",
        data={"language": "spa", "verbatim": "true"},
        files={"file": ("clip.m4a", b"fake-audio", "audio/mp4")},
    )
    assert resp.status_code == 200
    assert resp.json()["language_code"] == "spa"

    monkeypatch.setattr(server_mod, "MAX_UPLOAD_BYTES", 8)
    too_large = client.post(
        "/v1/transcribe/upload",
        data={"language": "eng"},
        files={"file": ("big.m4a", b"123456789", "audio/mp4")},
    )
    assert too_large.status_code == 413

    normalized = normalize_cohere_output(
        {
            "language": "ja",
            "chunks": [{"text": "こんにちは", "timestamp": [0.1, 0.5]}],
        },
        fallback_language="auto",
    )
    assert normalized["language_code"] == "jpn"
    assert normalized["words"][0]["text"] == "こんにちは"

    # When neither cohere_transcribe nor torch+transformers is present, OnnxCohereBackend raises RuntimeError instead of ImportError.
    import sys
    import types

    monkeypatch.setitem(
        sys.modules,
        "onnxruntime",
        types.SimpleNamespace(get_available_providers=lambda: ["CPUExecutionProvider"]),
    )
    monkeypatch.setattr("importlib.util.find_spec", lambda name: None)
    onnx_backend = OnnxCohereBackend("cohere-transcribe-2.0-nano")
    try:
        onnx_backend.load()
        assert False, "Expected RuntimeError when no backend dependencies are installed"
    except RuntimeError as exc:
        assert "OnnxCohereBackend" in str(exc)


def test_resolve_model_source_prefers_env_and_local_dir(tmp_path: Path, monkeypatch) -> None:
    from cohere_asr import transcriber as transcriber_mod

    fake_file = tmp_path / "app" / "asr-cohere" / "cohere_asr" / "transcriber.py"
    fake_file.parent.mkdir(parents=True)
    fake_file.write_text("", encoding="utf-8")
    monkeypatch.setattr(transcriber_mod, "__file__", str(fake_file))
    monkeypatch.delenv("COHERE_MODEL_PATH", raising=False)
    monkeypatch.delenv("SUBTITLE_COHERE_MODEL_DIR", raising=False)

    assert transcriber_mod.resolve_model_source("cohere-transcribe-2.0") == "CohereLabs/cohere-transcribe-2.0"

    default_dir = tmp_path / "app" / "backend" / "models" / "cohere-transcribe-2.0"
    default_dir.mkdir(parents=True)
    (default_dir / "config.json").write_text("{}", encoding="utf-8")
    assert transcriber_mod.resolve_model_source("cohere-transcribe-2.0") == str(default_dir)

    custom_dir = tmp_path / "custom-models"
    (custom_dir / "cohere-transcribe-2.0").mkdir(parents=True)
    (custom_dir / "cohere-transcribe-2.0" / "config.json").write_text("{}", encoding="utf-8")
    monkeypatch.setenv("SUBTITLE_COHERE_MODEL_DIR", str(custom_dir))
    assert transcriber_mod.resolve_model_source("cohere-transcribe-2.0") == str(custom_dir / "cohere-transcribe-2.0")

    explicit_dir = tmp_path / "explicit-model"
    explicit_dir.mkdir(parents=True)
    (explicit_dir / "config.json").write_text("{}", encoding="utf-8")
    monkeypatch.setenv("COHERE_MODEL_PATH", str(explicit_dir))
    assert transcriber_mod.resolve_model_source("cohere-transcribe-2.0") == str(explicit_dir)


def test_transformers_backend_transcribe_pcm_handles_words_and_silence() -> None:
    import io
    import types
    import wave
    from cohere_asr.transcriber import TransformersCohereBackend

    buf = io.BytesIO()
    with wave.open(buf, "wb") as wf:
        wf.setnchannels(1)
        wf.setsampwidth(2)
        wf.setframerate(16000)
        wf.writeframes(b"\x00\x00" * 1600)
    wav_bytes = buf.getvalue()

    class _FakeInputs(dict):
        def to(self, *_args, **_kwargs):
            return self

    class _FakeModel:
        device = "cpu"
        dtype = "float32"

        def __init__(self) -> None:
            self.calls = 0

        def generate(self, **_kwargs):
            self.calls += 1
            return types.SimpleNamespace(sequences=[[1, 2]], alignment_logits="logits")

    class _FakeProcessor:
        def __init__(self, decoded: list[str]) -> None:
            self.decoded = decoded
            self.aligned_called = False
            self.last_request: dict[str, object] = {}

        def apply_transcription_request(self, _audio, language=None, transcript_mode="verbatim"):
            self.last_request = {"language": language, "transcript_mode": transcript_mode}
            return _FakeInputs({"attention_mask": "mask", "audio_chunk_index": [(0, None)]})

        def decode(self, _sequences, skip_special_tokens=True):
            assert skip_special_tokens is True
            return self.decoded

        def align_word_timestamps(self, transcripts, alignment_logits, attention_mask, language=None, audio_chunk_index=None):
            self.aligned_called = True
            assert transcripts == ["hello world"]
            assert alignment_logits == "logits"
            assert attention_mask == "mask"
            assert language == "en"
            assert audio_chunk_index == [(0, None)]
            return [
                {
                    "text": "hello world",
                    "chunks": [
                        {"text": "hello", "timestamp": (0.12, 0.45)},
                        {"text": "world", "timestamp": (0.50, 0.90)},
                    ],
                }
            ]

    backend = TransformersCohereBackend("cohere-transcribe-2.0")
    backend.loaded = True
    backend._model = _FakeModel()
    backend._processor = _FakeProcessor(["hello world"])

    result = backend.transcribe_pcm(wav_bytes, 16000, "eng", True)
    assert backend._processor.last_request == {"language": "en", "transcript_mode": "verbatim"}
    assert backend._processor.aligned_called is True
    assert result["language_code"] == "eng"
    assert result["words"] == [
        {"text": "hello", "type": "word", "start": 0.12, "end": 0.45},
        {"text": "world", "type": "word", "start": 0.5, "end": 0.9},
    ]

    # Empty/silent decode skips alignment and returns empty words.
    silent_processor = _FakeProcessor(["   "])
    backend._processor = silent_processor
    silent_result = backend.transcribe_pcm(wav_bytes, 16000, "jpn", False)
    assert silent_processor.last_request == {"language": "ja", "transcript_mode": "clean"}
    assert silent_processor.aligned_called is False
    assert silent_result == {"language_code": "jpn", "language_probability": 0.99, "words": []}

    # Empty/silent decode in auto mode must not vote for English.
    auto_silent = backend.transcribe_pcm(wav_bytes, 16000, "auto", True)
    assert auto_silent == {"language_code": "auto", "language_probability": 0.0, "words": []}


def test_normalize_cohere_output_infers_script_language_in_auto_mode() -> None:
    from cohere_asr.transcriber import normalize_cohere_output

    cases = [
        ("مرحبا بالعالم", "ara"),
        ("今日は世界", "jpn"),
        ("안녕하세요", "kor"),
        ("你好世界", "cmn"),
        ("Καλημέρα", "ell"),
        ("hello world", "eng"),
    ]
    for sample, expected_lang in cases:
        normalized = normalize_cohere_output(
            {"chunks": [{"text": sample, "timestamp": (0.1, 0.5)}]},
            fallback_language="auto",
        )
        assert normalized["language_code"] == expected_lang
