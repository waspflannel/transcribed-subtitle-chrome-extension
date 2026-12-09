"""Tests for the Cohere Transcribe 2 sidecar HTTP lifecycle contract."""

from __future__ import annotations

import asyncio
import gc
import threading
import time
from pathlib import Path
from typing import Any

import numpy as np
from fastapi.testclient import TestClient

from cohere_asr import transcriber as transcriber_mod
from cohere_asr.server import create_app
from cohere_asr.transcriber import (
    CohereTranscriberService,
    MockCohereBackend,
    OnnxCohereBackend,
    TransformersCohereBackend,
    UnconfiguredBackend,
)


def _standby_service(tmp_path: Path, **kwargs: Any) -> CohereTranscriberService:
    service = CohereTranscriberService(
        model_variant="cohere-transcribe-2.0-nano",
        requested_backend="mock",
        allowed_audio_root=str(tmp_path),
        **kwargs,
    )
    service.unload()
    return service


def test_health_standby_for_unloaded_transformers_and_onnx_backends(tmp_path: Path) -> None:
    for backend in (
        TransformersCohereBackend("cohere-transcribe-2.0-nano"),
        OnnxCohereBackend("cohere-transcribe-2.0-nano"),
    ):
        service = CohereTranscriberService(
            model_variant="cohere-transcribe-2.0-nano",
            requested_backend="mock",
            allowed_audio_root=str(tmp_path),
        )
        service.backend = backend
        client = TestClient(create_app(service=service, auth_token=""))

        resp = client.get("/health")
        assert resp.status_code == 200
        data = resp.json()
        assert data["ok"] is True
        assert data["loaded"] is False
        assert data["model"] == "cohere-transcribe-2.0-nano"
        assert data["backend"] == backend.backend_name


def test_unconfigured_backend_health_load_503_and_idempotent_unload(tmp_path: Path) -> None:
    service = CohereTranscriberService(
        model_variant="cohere-transcribe-2.0-nano",
        requested_backend="mock",
        allowed_audio_root=str(tmp_path),
    )
    service.backend = UnconfiguredBackend("No ML runtime installed.")
    client = TestClient(create_app(service=service, auth_token=""))

    health = client.get("/health")
    assert health.status_code == 200
    assert health.json()["ok"] is False
    assert health.json()["loaded"] is False

    load_resp = client.post("/v1/load")
    assert load_resp.status_code == 503

    unload_resp = client.post("/v1/unload")
    assert unload_resp.status_code == 200
    assert unload_resp.json() == {
        "ok": True,
        "loaded": False,
        "model": "cohere-transcribe-2.0-nano",
    }


def test_load_default_variant_switch_and_unload_endpoints(tmp_path: Path) -> None:
    service = _standby_service(tmp_path)
    # Seed decode cache so we verify /v1/unload clears it.
    audio = tmp_path / "cached.wav"
    audio.write_bytes(b"RIFF-bytes")
    service.decode_cache.get_or_decode(str(audio), lambda _p: np.ones(8, dtype=np.float32))
    assert service.decode_cache.stats()["entries"] == 1

    client = TestClient(create_app(service=service, auth_token=""))

    # Standby before load.
    standby = client.get("/health").json()
    assert standby["ok"] is True
    assert standby["loaded"] is False
    assert service.last_used_at is None

    # POST /v1/load with no body loads the current default variant.
    loaded_default = client.post("/v1/load")
    assert loaded_default.status_code == 200
    assert loaded_default.json() == {
        "ok": True,
        "loaded": True,
        "model": "cohere-transcribe-2.0-nano",
        "backend": "mock",
        "device": "cpu",
    }
    assert service.last_used_at is not None

    # POST /v1/load with empty JSON body is also accepted.
    loaded_empty = client.post("/v1/load", json={})
    assert loaded_empty.status_code == 200
    assert loaded_empty.json()["loaded"] is True
    assert loaded_empty.json()["model"] == "cohere-transcribe-2.0-nano"

    # POST /v1/load with another variant switches and loads it.
    switched = client.post("/v1/load", json={"model": "cohere-transcribe-2.0"})
    assert switched.status_code == 200
    assert switched.json() == {
        "ok": True,
        "loaded": True,
        "model": "cohere-transcribe-2.0",
        "backend": "mock",
        "device": "cpu",
    }
    assert client.get("/health").json()["model"] == "cohere-transcribe-2.0"
    assert client.get("/health").json()["loaded"] is True

    # Invalid model variant returns 422.
    bad = client.post("/v1/load", json={"model": "nonexistent-model"})
    assert bad.status_code == 422

    # POST /v1/unload drops loaded state, evicts decode cache, and clears last_used_at.
    unloaded = client.post("/v1/unload")
    assert unloaded.status_code == 200
    assert unloaded.json() == {
        "ok": True,
        "loaded": False,
        "model": "cohere-transcribe-2.0",
    }
    assert service.decode_cache.stats()["entries"] == 0
    assert service.last_used_at is None
    assert client.get("/health").json()["ok"] is True
    assert client.get("/health").json()["loaded"] is False

    # Calling /v1/unload again is idempotent.
    unloaded_again = client.post("/v1/unload")
    assert unloaded_again.status_code == 200
    assert unloaded_again.json()["loaded"] is False


def test_lazy_auto_load_on_transcribe_endpoints_after_unload(tmp_path: Path) -> None:
    audio = tmp_path / "sample.m4a"
    audio.write_bytes(b"fake-audio")

    service = _standby_service(tmp_path)
    client = TestClient(create_app(service=service, auth_token=""))

    # 1. /v1/transcribe auto-loads after unload.
    assert client.get("/health").json()["loaded"] is False
    r1 = client.post("/v1/transcribe", json={"audio_path": str(audio), "language": "eng"})
    assert r1.status_code == 200
    assert client.get("/health").json()["loaded"] is True
    assert service.last_used_at is not None

    # 2. /v1/transcribe-batch auto-loads after unload.
    assert client.post("/v1/unload").status_code == 200
    assert client.get("/health").json()["loaded"] is False
    r2 = client.post(
        "/v1/transcribe-batch",
        json={
            "audio_path": str(audio),
            "language": "spa",
            "slices": [{"chunk_index": 0, "start_seconds": 0.0, "end_seconds": 5.0}],
        },
    )
    assert r2.status_code == 200
    assert client.get("/health").json()["loaded"] is True

    # 3. /v1/transcribe/upload auto-loads after unload.
    assert client.post("/v1/unload").status_code == 200
    assert client.get("/health").json()["loaded"] is False
    r3 = client.post(
        "/v1/transcribe/upload",
        data={"language": "jpn", "verbatim": "true"},
        files={"file": ("clip.m4a", b"fake-audio", "audio/mp4")},
    )
    assert r3.status_code == 200
    assert r3.json()["language_code"] == "jpn"
    assert client.get("/health").json()["loaded"] is True


def test_variant_switch_unloads_previous_backend_before_creating_new_backend(
    tmp_path: Path, monkeypatch
) -> None:
    events: list[str] = []

    class _SpyBackend:
        backend_name = "torch"
        device_name = "cuda"

        def __init__(self, variant: str) -> None:
            self.model_variant = variant
            self.loaded = False
            events.append(f"create:{variant}")

        def load(self) -> None:
            self.loaded = True
            events.append(f"load:{self.model_variant}")

        def unload(self) -> None:
            self.loaded = False
            events.append(f"unload:{self.model_variant}")

        def transcribe_pcm(self, pcm_audio, sample_rate, language, verbatim):
            if not self.loaded:
                self.load()
            return {"language_code": "eng", "language_probability": 0.99, "words": []}

        def transcribe_pcm_batch(self, pcm_audios, sample_rate, language, verbatim):
            return [self.transcribe_pcm(b"", sample_rate, language, verbatim) for _ in pcm_audios]

        def transcribe_array(self, audio_array, sample_rate, language, verbatim):
            if not self.loaded:
                self.load()
            return {"language_code": "eng", "language_probability": 0.99, "words": []}

        def transcribe_arrays_batch(self, audio_arrays, sample_rate, language, verbatim):
            return [self.transcribe_array(arr, sample_rate, language, verbatim) for arr in audio_arrays]

    monkeypatch.setattr(
        transcriber_mod,
        "select_backend",
        lambda variant, requested="auto": _SpyBackend(variant),
    )

    service = CohereTranscriberService(
        model_variant="cohere-transcribe-2.0-nano",
        requested_backend="torch",
        allowed_audio_root=str(tmp_path),
    )
    client = TestClient(create_app(service=service, auth_token=""))

    # Load initial nano model.
    assert client.post("/v1/load").status_code == 200
    assert events == ["create:cohere-transcribe-2.0-nano", "load:cohere-transcribe-2.0-nano"]

    # Switch to full 2.0 via /v1/load: must unload nano BEFORE creating/loading 2.0.
    events.clear()
    resp = client.post("/v1/load", json={"model": "cohere-transcribe-2.0"})
    assert resp.status_code == 200
    assert events == [
        "unload:cohere-transcribe-2.0-nano",
        "create:cohere-transcribe-2.0",
        "load:cohere-transcribe-2.0",
    ]

    # Switch back to nano via /v1/transcribe: must unload 2.0 BEFORE creating/loading nano.
    audio = tmp_path / "clip.wav"
    audio.write_bytes(b"RIFF-bytes")
    monkeypatch.setattr(
        transcriber_mod,
        "_decode_file_to_float32_array",
        lambda path, ffmpeg_binary="ffmpeg", sample_rate=16000: np.ones(1600, dtype=np.float32),
    )
    events.clear()
    tr = client.post(
        "/v1/transcribe",
        json={
            "audio_path": str(audio),
            "language": "eng",
            "model": "cohere-transcribe-2.0-nano",
        },
    )
    assert tr.status_code == 200
    assert events == [
        "unload:cohere-transcribe-2.0",
        "create:cohere-transcribe-2.0-nano",
        "load:cohere-transcribe-2.0-nano",
    ]


def test_transformers_and_onnx_backend_unload_drops_references_and_clears_cuda_cache(
    monkeypatch,
) -> None:
    gc_calls = 0
    cuda_calls = 0

    monkeypatch.setattr(gc, "collect", lambda: (_mark_gc()))
    monkeypatch.setattr(transcriber_mod, "_clear_cuda_cache", lambda: (_mark_cuda()))

    def _mark_gc() -> int:
        nonlocal gc_calls
        gc_calls += 1
        return 0

    def _mark_cuda() -> None:
        nonlocal cuda_calls
        cuda_calls += 1

    # TransformersCohereBackend.unload()
    tf_backend = TransformersCohereBackend("cohere-transcribe-2.0-nano")
    tf_backend._model = object()
    tf_backend._processor = object()
    tf_backend.loaded = True

    tf_backend.unload()
    assert tf_backend._model is None
    assert tf_backend._processor is None
    assert tf_backend.loaded is False
    assert gc_calls == 1
    assert cuda_calls == 1

    # OnnxCohereBackend.unload() with nested TransformersCohereBackend fallback
    nested_tf = TransformersCohereBackend("cohere-transcribe-2.0-nano")
    nested_tf._model = object()
    nested_tf._processor = object()
    nested_tf.loaded = True

    onnx_backend = OnnxCohereBackend("cohere-transcribe-2.0-nano")
    onnx_backend._engine = nested_tf
    onnx_backend.loaded = True

    onnx_backend.unload()
    assert nested_tf._model is None
    assert nested_tf._processor is None
    assert nested_tf.loaded is False
    assert onnx_backend._engine is None
    assert onnx_backend.loaded is False
    assert gc_calls == 3  # 1 (tf) + 1 (nested_tf) + 1 (onnx)
    assert cuda_calls == 3

    # MockCohereBackend.unload()
    mock_backend = MockCohereBackend("cohere-transcribe-2.0-nano")
    assert mock_backend.loaded is True
    mock_backend.unload()
    assert mock_backend.loaded is False


def test_auth_token_enforcement_on_load_and_unload(tmp_path: Path) -> None:
    service = _standby_service(tmp_path)
    client = TestClient(create_app(service=service, auth_token="top-secret-token"))

    # /health stays accessible without auth token.
    assert client.get("/health").status_code == 200

    # /v1/load and /v1/unload reject missing or wrong bearer tokens.
    assert client.post("/v1/load").status_code == 401
    assert client.post("/v1/load", headers={"Authorization": "Bearer wrong"}).status_code == 401
    assert client.post("/v1/unload").status_code == 401
    assert client.post("/v1/unload", headers={"Authorization": "Bearer wrong"}).status_code == 401

    # Valid bearer token succeeds.
    headers = {"Authorization": "Bearer top-secret-token"}
    load_resp = client.post("/v1/load", headers=headers)
    assert load_resp.status_code == 200
    assert load_resp.json()["loaded"] is True

    unload_resp = client.post("/v1/unload", headers=headers)
    assert unload_resp.status_code == 200
    assert unload_resp.json()["loaded"] is False


def test_unload_model_waits_for_inflight_transcription(tmp_path: Path) -> None:
    audio = tmp_path / "sample.m4a"
    audio.write_bytes(b"fake-audio")

    started = threading.Event()
    release = threading.Event()
    order: list[str] = []

    class _BlockingMockBackend(MockCohereBackend):
        def transcribe_pcm(self, pcm_audio, sample_rate, language, verbatim):
            order.append("transcribe_start")
            started.set()
            assert release.wait(timeout=2.0)
            result = super().transcribe_pcm(pcm_audio, sample_rate, language, verbatim)
            order.append("transcribe_end")
            return result

        def unload(self) -> None:
            order.append("unload")
            super().unload()

    async def _run() -> None:
        service = CohereTranscriberService(
            model_variant="cohere-transcribe-2.0-nano",
            requested_backend="mock",
            allowed_audio_root=str(tmp_path),
        )
        service.backend = _BlockingMockBackend("cohere-transcribe-2.0-nano")

        transcribe_task = asyncio.create_task(
            service.transcribe_file_slice(str(audio), language="eng")
        )
        await asyncio.to_thread(started.wait, 2.0)

        unload_task = asyncio.create_task(service.unload_model())
        await asyncio.sleep(0.03)
        # Unload must still be blocked on the semaphore while transcription runs.
        assert order == ["transcribe_start"]
        assert service.backend.loaded is True

        release.set()
        await asyncio.gather(transcribe_task, unload_task)
        assert order == ["transcribe_start", "transcribe_end", "unload"]
        assert service.backend.loaded is False

    asyncio.run(_run())


def test_idle_auto_unload_env_and_clock_and_lifespan_task(tmp_path: Path, monkeypatch) -> None:
    # 1. Default COHERE_ASR_IDLE_UNLOAD_SECONDS is 0.0 (disabled).
    monkeypatch.delenv("COHERE_ASR_IDLE_UNLOAD_SECONDS", raising=False)
    default_svc = CohereTranscriberService(requested_backend="mock", allowed_audio_root=str(tmp_path))
    assert default_svc.idle_unload_seconds == 0.0

    # 2. Reads COHERE_ASR_IDLE_UNLOAD_SECONDS from env.
    monkeypatch.setenv("COHERE_ASR_IDLE_UNLOAD_SECONDS", "120")
    env_svc = CohereTranscriberService(requested_backend="mock", allowed_audio_root=str(tmp_path))
    assert env_svc.idle_unload_seconds == 120.0

    # 3. Deterministic clock check on unload_if_idle().
    now = [100.0]
    clock_svc = CohereTranscriberService(
        requested_backend="mock",
        allowed_audio_root=str(tmp_path),
        idle_unload_seconds=30.0,
        clock=lambda: now[0],
    )
    assert clock_svc.backend.loaded is True
    assert clock_svc.last_used_at == 100.0

    async def _check_clock() -> None:
        now[0] = 120.0
        assert await clock_svc.unload_if_idle() is False
        assert clock_svc.backend.loaded is True

        # Active semaphore prevents idle unload even past threshold.
        now[0] = 150.0
        async with clock_svc._semaphore:
            assert await clock_svc.unload_if_idle() is False
            assert clock_svc.backend.loaded is True

        # Once semaphore is free and idle >= threshold, unloads cleanly.
        assert await clock_svc.unload_if_idle() is True
        assert clock_svc.backend.loaded is False
        assert clock_svc.last_used_at is None

    asyncio.run(_check_clock())

    # 4. Lifespan background task auto-unloads after threshold and cancels cleanly on shutdown.
    monkeypatch.delenv("COHERE_ASR_IDLE_UNLOAD_SECONDS", raising=False)
    live_svc = _standby_service(tmp_path, idle_unload_seconds=0.06)
    with TestClient(create_app(service=live_svc, auth_token="")) as client:
        assert client.post("/v1/load").status_code == 200
        assert client.get("/health").json()["loaded"] is True

        deadline = time.monotonic() + 1.5
        while time.monotonic() < deadline:
            if client.get("/health").json()["loaded"] is False:
                break
            time.sleep(0.02)

        health = client.get("/health").json()
        assert health["ok"] is True
        assert health["loaded"] is False
