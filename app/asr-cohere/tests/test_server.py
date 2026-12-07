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
