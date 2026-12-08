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


def test_decoded_audio_cache_hit_invalidation_lru_bytes_ttl_and_evict(tmp_path: Path) -> None:
    import os
    import numpy as np
    from cohere_asr.transcriber import DecodedAudioCache

    now = [100.0]
    cache = DecodedAudioCache(max_entries=2, max_bytes=32, ttl_seconds=60.0, clock=lambda: now[0])

    f1 = tmp_path / "a.m4a"
    f2 = tmp_path / "b.m4a"
    f3 = tmp_path / "c.m4a"
    f1.write_bytes(b"aaaa")
    f2.write_bytes(b"bbbb")
    f3.write_bytes(b"cccc")

    calls: list[str] = []

    def decode_4(path: str) -> np.ndarray:
        calls.append(Path(path).name)
        return np.ones(4, dtype=np.float32)  # 16 bytes

    # Miss then hit on same file.
    a1 = cache.get_or_decode(str(f1), decode_4)
    a1_again = cache.get_or_decode(str(f1), decode_4)
    assert a1 is a1_again
    assert calls == ["a.m4a"]
    assert cache.stats()["hits"] == 1
    assert cache.stats()["misses"] == 1

    # Add f2 (32 bytes total = max_bytes), touch f1 so f2 is LRU, then add f3 -> f2 evicted.
    cache.get_or_decode(str(f2), decode_4)
    cache.get_or_decode(str(f1), decode_4)
    cache.get_or_decode(str(f3), decode_4)
    assert cache.stats()["entries"] == 2
    assert cache.stats()["total_bytes"] == 32
    assert calls == ["a.m4a", "b.m4a", "c.m4a"]

    # f1 still cached, f2 was evicted.
    cache.get_or_decode(str(f1), decode_4)
    assert calls == ["a.m4a", "b.m4a", "c.m4a"]
    cache.get_or_decode(str(f2), decode_4)
    assert calls == ["a.m4a", "b.m4a", "c.m4a", "b.m4a"]

    # Modifying f2 size/mtime invalidates previous entry and evicts stale revision.
    f2.write_bytes(b"bbbb-updated")
    os.utime(f2, ns=(f2.stat().st_atime_ns, f2.stat().st_mtime_ns + 1_000_000))
    cache.get_or_decode(str(f2), decode_4)
    assert calls[-1] == "b.m4a"
    assert cache.stats()["entries"] == 2

    # Oversized array (> max_bytes) returns cleanly without being cached or evicting existing entries.
    big = tmp_path / "big.m4a"
    big.write_bytes(b"big")
    out = cache.get_or_decode(str(big), lambda _p: np.zeros(16, dtype=np.float32))  # 64 bytes > 32
    assert len(out) == 16
    assert cache.stats()["total_bytes"] <= 32

    # TTL expiration evicts stale entries on next lookup.
    now[0] += 61.0
    assert cache.stats()["entries"] == 0
    cache.get_or_decode(str(f1), decode_4)
    assert cache.stats()["entries"] == 1

    # Explicit path eviction and full clear.
    assert cache.evict(str(f1)) == 1
    assert cache.stats()["entries"] == 0
    cache.get_or_decode(str(f1), decode_4)
    cache.get_or_decode(str(f2), decode_4)
    assert cache.evict() == 2
    assert cache.stats()["entries"] == 0


def test_single_decode_reused_across_transcribe_and_batch_with_ram_slicing(tmp_path: Path, monkeypatch) -> None:
    import numpy as np
    from cohere_asr import transcriber as transcriber_mod

    audio = tmp_path / "clip.wav"
    audio.write_bytes(b"RIFF-real-looking-bytes")

    # 20 seconds of deterministic ramp at 16 kHz.
    full_pcm = np.arange(20 * 16000, dtype=np.float32)
    decode_calls = 0

    def fake_decode(path: str, ffmpeg_binary: str = "ffmpeg", sample_rate: int = 16000) -> np.ndarray:
        nonlocal decode_calls
        decode_calls += 1
        assert Path(path) == audio.resolve()
        assert sample_rate == 16000
        return full_pcm

    monkeypatch.setattr(transcriber_mod, "_decode_file_to_float32_array", fake_decode)

    recorded_batches: list[list[int]] = []

    class _RecordingBackend:
        backend_name = "torch"
        device_name = "cpu"
        loaded = True
        max_batch_size = 8

        def load(self) -> None:
            self.loaded = True

        def transcribe_pcm(self, pcm_audio, sample_rate, language, verbatim):
            raise AssertionError("Expected array path, not WAV pcm path")

        def transcribe_pcm_batch(self, pcm_audios, sample_rate, language, verbatim):
            raise AssertionError("Expected array batch path")

        def transcribe_array(self, audio_array, sample_rate, language, verbatim):
            return self.transcribe_arrays_batch([audio_array], sample_rate, language, verbatim)[0]

        def transcribe_arrays_batch(self, audio_arrays, sample_rate, language, verbatim):
            recorded_batches.append([len(arr) for arr in audio_arrays])
            out = []
            for idx, arr in enumerate(audio_arrays):
                if len(arr) == 0:
                    out.append({"language_code": "eng", "language_probability": 0.99, "words": []})
                else:
                    out.append(
                        {
                            "language_code": "eng",
                            "language_probability": 0.99,
                            "words": [{"text": f"s{int(arr[0])}-{idx}", "type": "word", "start": 0.1, "end": 0.5}],
                        }
                    )
            return out

    service = CohereTranscriberService(
        model_variant="cohere-transcribe-2.0",
        requested_backend="mock",
        allowed_audio_root=str(tmp_path),
    )
    service.backend = _RecordingBackend()
    client = TestClient(create_app(service=service, auth_token=""))

    # Opening single-slice request decodes file once.
    r0 = client.post(
        "/v1/transcribe",
        json={"audio_path": str(audio), "language": "eng", "start_seconds": 0.0, "end_seconds": 5.0},
    )
    assert r0.status_code == 200
    assert r0.json()["words"][0]["text"] == "s0-0"

    # Follow-up batch reuses cached decoded PCM (zero extra decodes), including an EOF empty slice.
    rb = client.post(
        "/v1/transcribe-batch",
        json={
            "audio_path": str(audio),
            "language": "eng",
            "slices": [
                {"chunk_index": 1, "start_seconds": 4.0, "end_seconds": 10.0},
                {"chunk_index": 2, "start_seconds": 10.0, "end_seconds": 16.0},
                {"chunk_index": 3, "start_seconds": 25.0, "end_seconds": 30.0},
            ],
        },
    )
    assert rb.status_code == 200
    assert decode_calls == 1
    assert recorded_batches == [[80000], [96000, 96000, 0]]
    rows = rb.json()["results"]
    assert [row["chunk_index"] for row in rows] == [1, 2, 3]
    assert rows[0]["payload"]["words"][0]["text"] == f"s{4 * 16000}-0"
    assert rows[1]["payload"]["words"][0]["text"] == f"s{10 * 16000}-1"
    assert rows[2]["payload"]["words"] == []

    # Invalid slice (> 35s) in batch returns 422 before decoding/inference.
    bad_batch = client.post(
        "/v1/transcribe-batch",
        json={
            "audio_path": str(audio),
            "language": "eng",
            "slices": [{"chunk_index": 0, "start_seconds": 0.0, "end_seconds": 40.0}],
        },
    )
    assert bad_batch.status_code == 422


def test_transformers_backend_gpu_batching_empty_slices_subbatches_and_oom_fallback(monkeypatch) -> None:
    import types
    import numpy as np
    from cohere_asr import transcriber as transcriber_mod
    from cohere_asr.transcriber import TransformersCohereBackend

    class _FakeInputs(dict):
        def to(self, *_args, **_kwargs):
            return self

    class _BatchFakeModel:
        device = "cpu"
        dtype = "float32"

        def __init__(self, fail_over_batch_size: int | None = None) -> None:
            self.batch_sizes_seen: list[int] = []
            self.fail_over_batch_size = fail_over_batch_size

        def generate(self, **kwargs):
            batch_size = kwargs["batch_size"]
            self.batch_sizes_seen.append(batch_size)
            if self.fail_over_batch_size is not None and batch_size > self.fail_over_batch_size:
                raise RuntimeError("CUDA out of memory. Tried to allocate 2.00 GiB")
            return types.SimpleNamespace(sequences=kwargs["tags"], alignment_logits=kwargs["tags"])

    class _BatchFakeProcessor:
        def apply_transcription_request(self, audio, language=None, transcript_mode="verbatim"):
            items = audio if isinstance(audio, list) else [audio]
            tags = [f"w{int(arr[0])}" if float(arr[0]) >= 0 else "   " for arr in items]
            return _FakeInputs(
                {
                    "attention_mask": [1] * len(items),
                    "audio_chunk_index": [(i, None) for i in range(len(items))],
                    "batch_size": len(items),
                    "tags": tags,
                }
            )

        def decode(self, sequences, skip_special_tokens=True):
            assert skip_special_tokens is True
            return list(sequences)

        def align_word_timestamps(self, transcripts, alignment_logits, attention_mask, language=None, audio_chunk_index=None):
            out = []
            for text in transcripts:
                if not text.strip():
                    out.append({"text": "", "chunks": []})
                else:
                    out.append({"text": text, "chunks": [{"text": text, "timestamp": (0.1, 0.4)}]})
            return out

    # 1. Single batched forward pass with an empty 0-length slice and a silent decoded slice.
    backend = TransformersCohereBackend("cohere-transcribe-2.0", max_batch_size=8, torch_compile=False)
    backend.loaded = True
    backend._model = _BatchFakeModel()
    backend._processor = _BatchFakeProcessor()

    a0 = np.full(1600, 10.0, dtype=np.float32)
    a1 = np.empty(0, dtype=np.float32)  # zero-length slice skipped before GPU
    a2 = np.full(1600, -1.0, dtype=np.float32)  # decodes to whitespace
    a3 = np.full(1600, 30.0, dtype=np.float32)

    results = backend.transcribe_arrays_batch([a0, a1, a2, a3], 16000, "eng", True)
    assert backend._model.batch_sizes_seen == [3]
    assert [r["words"][0]["text"] if r["words"] else None for r in results] == ["w10", None, None, "w30"]

    # 2. Sub-batching with max_batch_size=2 preserves exact caller order even after length grouping.
    backend.max_batch_size = 2
    backend._model = _BatchFakeModel()
    arrays = [
        np.full(4000, 0.0, dtype=np.float32),
        np.full(1000, 1.0, dtype=np.float32),
        np.full(3000, 2.0, dtype=np.float32),
        np.full(2000, 3.0, dtype=np.float32),
        np.full(5000, 4.0, dtype=np.float32),
    ]
    sub_results = backend.transcribe_arrays_batch(arrays, 16000, "eng", True)
    assert backend._model.batch_sizes_seen == [2, 2, 1]
    assert [r["words"][0]["text"] for r in sub_results] == ["w0", "w1", "w2", "w3", "w4"]

    # 3. OOM-safe fallback clears CUDA cache and splits 4 -> 2 + 2 -> 1 + 1 + 1 + 1.
    cleared = [0]
    monkeypatch.setattr(transcriber_mod, "_clear_cuda_cache", lambda: cleared.__setitem__(0, cleared[0] + 1))
    backend.max_batch_size = 8
    backend._model = _BatchFakeModel(fail_over_batch_size=1)
    oom_arrays = [np.full(1600, float(i), dtype=np.float32) for i in range(4)]
    oom_results = backend.transcribe_arrays_batch(oom_arrays, 16000, "eng", True)
    assert cleared[0] == 3  # once for 4, once for left 2, once for right 2
    assert backend._model.batch_sizes_seen == [4, 2, 1, 1, 2, 1, 1]
    assert [r["words"][0]["text"] for r in oom_results] == ["w0", "w1", "w2", "w3"]

    # 4. COHERE_ASR_TORCH_COMPILE defaults to False.
    monkeypatch.delenv("COHERE_ASR_TORCH_COMPILE", raising=False)
    assert TransformersCohereBackend("cohere-transcribe-2.0").torch_compile is False
    monkeypatch.setenv("COHERE_ASR_TORCH_COMPILE", "true")
    assert TransformersCohereBackend("cohere-transcribe-2.0").torch_compile is True
