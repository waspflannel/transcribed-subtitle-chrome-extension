"""Cohere Transcribe 2 inference engine with local slice decoding and safety bounds."""

from __future__ import annotations

import asyncio
import importlib.util
import io
import os
import subprocess
import tempfile
import wave
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Protocol

from .languages import is_supported_language, to_catalog_language, to_cohere_language

MODEL_IDS: dict[str, str] = {
    "cohere-transcribe-2.0": "CohereLabs/cohere-transcribe-2.0",
    "cohere-transcribe-2.0-nano": "CohereLabs/cohere-transcribe-2.0-nano",
}

MAX_CHUNK_SECONDS: float = 35.0


@dataclass(frozen=True)
class SliceSpec:
    """Audio slice relative to a local file."""

    start_seconds: float
    end_seconds: float

    def duration(self) -> float:
        return max(0.0, self.end_seconds - self.start_seconds)


class CohereBackend(Protocol):
    """Protocol implemented by Transformers, ONNX, and Mock backends."""

    backend_name: str
    device_name: str
    loaded: bool

    def load(self) -> None: ...

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]: ...


def _wav_bytes_to_float32_array(pcm_audio: bytes) -> tuple[Any, int]:
    """Decode WAV bytes in memory without touching disk."""
    import numpy as np

    if importlib.util.find_spec("soundfile") is not None:
        import soundfile as sf

        data, sample_rate = sf.read(io.BytesIO(pcm_audio), dtype="float32", always_2d=False)
        if getattr(data, "ndim", 1) > 1:
            data = data.mean(axis=1)
        return np.asarray(data, dtype=np.float32), int(sample_rate)

    with wave.open(io.BytesIO(pcm_audio), "rb") as wf:
        sample_rate = wf.getframerate()
        channels = wf.getnchannels()
        sample_width = wf.getsampwidth()
        frames = wf.readframes(wf.getnframes())

    if sample_width == 2:
        pcm = np.frombuffer(frames, dtype=np.int16).astype(np.float32) / 32768.0
    elif sample_width == 4:
        pcm = np.frombuffer(frames, dtype=np.int32).astype(np.float32) / 2147483648.0
    else:
        raise RuntimeError(f"Unsupported WAV sample width: {sample_width} bytes.")

    if channels > 1:
        pcm = pcm.reshape(-1, channels).mean(axis=1)
    return pcm, int(sample_rate)


def _write_temp_file_closed(data: bytes, suffix: str) -> str:
    """Write bytes to a closed temporary file so Windows child processes can open it."""
    tmp = tempfile.NamedTemporaryFile(suffix=suffix, delete=False)
    try:
        tmp.write(data)
        tmp.flush()
    finally:
        tmp.close()
    return tmp.name


def _decode_slice_to_wav_bytes(
    audio_path: str,
    start_seconds: float | None,
    end_seconds: float | None,
    ffmpeg_binary: str = "ffmpeg",
) -> bytes:
    """Decode an audio file slice to 16 kHz mono WAV bytes using FFmpeg."""
    command: list[str] = [ffmpeg_binary, "-hide_banner", "-nostdin", "-loglevel", "error"]
    if start_seconds is not None and start_seconds > 0:
        command.extend(["-ss", f"{start_seconds:.3f}"])
    if end_seconds is not None:
        duration = max(0.05, end_seconds - (start_seconds or 0.0))
        command.extend(["-t", f"{duration:.3f}"])
    command.extend(["-i", audio_path, "-vn", "-ac", "1", "-ar", "16000", "-f", "wav", "pipe:1"])
    completed = subprocess.run(command, capture_output=True, check=False, timeout=60)
    if completed.returncode != 0 or not completed.stdout:
        raise RuntimeError(f"FFmpeg audio decode failed with exit code {completed.returncode}")
    return completed.stdout


class MockCohereBackend:
    """Deterministic in-memory backend for unit/integration tests without model weights."""

    backend_name = "mock"
    device_name = "cpu"
    loaded = True

    def __init__(self, model_variant: str = "cohere-transcribe-2.0-nano") -> None:
        self.model_variant = model_variant

    def load(self) -> None:
        self.loaded = True

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        lang = to_catalog_language(language)
        sample_words = {
            "jpn": [("こんにちは", 0.10, 0.55), ("世界", 0.60, 1.05)],
            "cmn": [("你好", 0.10, 0.50), ("世界", 0.55, 0.95)],
            "spa": [("hola", 0.10, 0.45), ("mundo", 0.50, 0.95)],
            "fra": [("bonjour", 0.10, 0.50), ("monde", 0.55, 0.95)],
        }.get(lang, [("hello", 0.10, 0.45), ("world", 0.50, 0.90)])
        return {
            "language_code": lang,
            "language_probability": 0.99,
            "words": [
                {"text": word, "type": "word", "start": round(start, 3), "end": round(end, 3)}
                for word, start, end in sample_words
            ],
        }


class TransformersCohereBackend:
    """Hugging Face Transformers inference backend for Cohere Transcribe 2."""

    backend_name = "torch"

    def __init__(self, model_variant: str) -> None:
        self.model_variant = model_variant
        self.repo_id = MODEL_IDS[model_variant]
        self.device_name = "cpu"
        self.loaded = False
        self._pipe: Any = None

    def load(self) -> None:
        if self.loaded:
            return
        import torch
        from transformers import pipeline

        if torch.cuda.is_available():
            self.device_name = "cuda"
            dtype = torch.bfloat16
            device: Any = "cuda:0"
        elif getattr(torch.backends, "mps", None) and torch.backends.mps.is_available():
            self.device_name = "mps"
            dtype = torch.float16
            device = "mps"
        else:
            self.device_name = "cpu"
            dtype = torch.float32
            device = "cpu"

        self._pipe = pipeline(
            "automatic-speech-recognition",
            model=self.repo_id,
            torch_dtype=dtype,
            device=device,
        )
        self.loaded = True

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        if not self.loaded:
            self.load()

        generate_kwargs: dict[str, Any] = {}
        cohere_lang = to_cohere_language(language)
        if cohere_lang is not None:
            generate_kwargs["language"] = cohere_lang

        audio_array, decoded_rate = _wav_bytes_to_float32_array(pcm_audio)
        pipe_input = {"array": audio_array, "sampling_rate": decoded_rate or sample_rate}
        try:
            result = self._pipe(
                pipe_input,
                return_timestamps="word",
                generate_kwargs=generate_kwargs,
            )
        except (TypeError, ValueError) as exc:
            if "return_timestamps" not in str(exc):
                raise
            result = self._pipe(
                pipe_input,
                return_timestamps=True,
                generate_kwargs=generate_kwargs,
            )

        return normalize_cohere_output(result, fallback_language=language)


class OnnxCohereBackend:
    """ONNX Runtime inference backend for quantized local/CPU execution."""

    backend_name = "onnx"

    def __init__(self, model_variant: str) -> None:
        self.model_variant = model_variant
        self.repo_id = MODEL_IDS[model_variant]
        self.device_name = "cpu"
        self.loaded = False
        self._engine: Any = None

    def load(self) -> None:
        if self.loaded:
            return
        import onnxruntime as ort

        providers = ort.get_available_providers()
        if "DmlExecutionProvider" in providers:
            self.device_name = "directml"
        elif "CUDAExecutionProvider" in providers:
            self.device_name = "cuda"
        else:
            self.device_name = "cpu"

        # Delegate to community cohere-transcribe ONNX runner when installed,
        # or fall back to Transformers pipeline only if torch + transformers are installed.
        if importlib.util.find_spec("cohere_transcribe") is not None:
            import cohere_transcribe  # type: ignore

            self._engine = cohere_transcribe.load(self.repo_id, backend="onnx")
        elif (
            importlib.util.find_spec("torch") is not None
            and importlib.util.find_spec("transformers") is not None
        ):
            fallback = TransformersCohereBackend(self.model_variant)
            fallback.load()
            self._engine = fallback
        else:
            raise RuntimeError(
                "OnnxCohereBackend requires 'cohere_transcribe' or the 'torch' extras to be installed."
            )
        self.loaded = True

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        if not self.loaded:
            self.load()
        if isinstance(self._engine, TransformersCohereBackend):
            return self._engine.transcribe_pcm(pcm_audio, sample_rate, language, verbatim)

        tmp_path = _write_temp_file_closed(pcm_audio, ".wav")
        try:
            result = self._engine.transcribe(
                tmp_path,
                language=to_cohere_language(language),
                word_timestamps=True,
                verbatim=verbatim,
            )
        finally:
            try:
                os.unlink(tmp_path)
            except OSError:
                pass
        return normalize_cohere_output(result, fallback_language=language)


def normalize_cohere_output(raw: dict[str, Any], fallback_language: str | None = None) -> dict[str, Any]:
    """Normalize Transformers/ONNX word chunks into Scribe-compatible word entries."""
    chunks = raw.get("chunks") or raw.get("words") or []
    words: list[dict[str, Any]] = []
    chunk_language: str | None = None
    for item in chunks:
        if chunk_language is None and isinstance(item, dict):
            cand = item.get("language") or item.get("language_code")
            if isinstance(cand, str) and cand.strip():
                chunk_language = cand.strip()
        text = str(item.get("text", "")).strip()
        if not text:
            continue
        if "timestamp" in item and isinstance(item["timestamp"], (list, tuple)) and len(item["timestamp"]) == 2:
            start, end = item["timestamp"]
        else:
            start, end = item.get("start"), item.get("end")

        entry: dict[str, Any] = {"text": text, "type": "word"}
        if start is not None and end is not None:
            start_f = max(0.0, float(start))
            end_f = max(start_f, float(end))
            entry["start"] = round(start_f, 3)
            entry["end"] = round(end_f, 3)
        words.append(entry)

    detected = raw.get("language") or raw.get("language_code") or chunk_language
    if not detected and fallback_language and fallback_language.strip().lower() not in ("", "auto"):
        detected = fallback_language
    prob = raw.get("language_probability", 0.99)
    return {
        "language_code": to_catalog_language(str(detected) if detected else "eng"),
        "language_probability": float(prob) if isinstance(prob, (int, float)) else 0.99,
        "words": words,
    }


def select_backend(model_variant: str, requested_backend: str = "auto") -> CohereBackend:
    """Resolve the inference backend from environment/hardware capabilities."""
    if model_variant not in MODEL_IDS:
        raise ValueError(f"Unknown Cohere model variant: {model_variant}")
    backend = requested_backend.strip().lower()
    if backend == "mock":
        return MockCohereBackend(model_variant)
    if backend == "onnx":
        return OnnxCohereBackend(model_variant)
    if backend == "torch":
        return TransformersCohereBackend(model_variant)

    # Auto selection: prefer PyTorch CUDA/MPS when available, else ONNX/CPU.
    if importlib.util.find_spec("torch") is not None:
        import torch

        if torch.cuda.is_available() or (
            getattr(torch.backends, "mps", None) and torch.backends.mps.is_available()
        ):
            return TransformersCohereBackend(model_variant)
    if importlib.util.find_spec("onnxruntime") is not None:
        return OnnxCohereBackend(model_variant)
    if importlib.util.find_spec("transformers") is not None:
        return TransformersCohereBackend(model_variant)
    raise RuntimeError("Neither torch/transformers nor onnxruntime is installed for cohere-asr-sidecar.")


class UnconfiguredBackend:
    """Deferred placeholder when no ML runtime is installed yet."""

    backend_name = "unconfigured"
    device_name = "none"
    loaded = False

    def __init__(self, reason: str) -> None:
        self.reason = reason

    def load(self) -> None:
        raise RuntimeError(self.reason)

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        raise RuntimeError(self.reason)


class CohereTranscriberService:
    """Thread-safe/async-safe wrapper owning one hot model and enforcing path & slice invariants."""

    def __init__(
        self,
        model_variant: str = "cohere-transcribe-2.0-nano",
        requested_backend: str = "auto",
        allowed_audio_root: str | None = None,
        ffmpeg_binary: str = "ffmpeg",
    ) -> None:
        self.model_variant = model_variant
        self.requested_backend = requested_backend
        self.allowed_audio_root = (
            os.path.realpath(allowed_audio_root) if allowed_audio_root else None
        )
        self.ffmpeg_binary = ffmpeg_binary
        try:
            self.backend: CohereBackend = select_backend(model_variant, requested_backend)
        except RuntimeError as exc:
            self.backend = UnconfiguredBackend(str(exc))
        self._semaphore = asyncio.Semaphore(1)

    def ensure_loaded(self) -> None:
        self.backend.load()

    def _switch_model_if_needed(self, model_variant: str | None) -> None:
        if not model_variant or model_variant == self.model_variant:
            return
        if model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        if isinstance(self.backend, MockCohereBackend):
            self.model_variant = model_variant
            self.backend.model_variant = model_variant
            return
        self.backend = select_backend(model_variant, self.requested_backend)
        self.model_variant = model_variant

    def validate_audio_path(self, audio_path: str) -> str:
        """Confine audio_path strictly inside SUBTITLE_AUDIO_TEMP_DIR to block arbitrary file reads."""
        if not self.allowed_audio_root:
            raise PermissionError("Local audio_path access requires SUBTITLE_AUDIO_TEMP_DIR.")
        resolved = os.path.realpath(audio_path)
        root_norm = os.path.normcase(self.allowed_audio_root)
        target_norm = os.path.normcase(resolved)
        try:
            common = os.path.commonpath([root_norm, target_norm])
        except ValueError as exc:
            raise PermissionError("audio_path must reside inside SUBTITLE_AUDIO_TEMP_DIR.") from exc
        if common != root_norm:
            raise PermissionError("audio_path must reside inside SUBTITLE_AUDIO_TEMP_DIR.")
        if not Path(resolved).is_file():
            raise FileNotFoundError(f"Audio file not found: {resolved}")
        return resolved

    def validate_slice(self, start_seconds: float | None, end_seconds: float | None) -> None:
        if start_seconds is not None and start_seconds < 0:
            raise ValueError("start_seconds must be non-negative.")
        if start_seconds is not None and end_seconds is not None and end_seconds <= start_seconds:
            raise ValueError("end_seconds must exceed start_seconds.")
        if end_seconds is not None and (end_seconds - (start_seconds or 0.0)) > MAX_CHUNK_SECONDS:
            raise ValueError(
                f"Slice duration exceeds {MAX_CHUNK_SECONDS}s safe Conformer encoder limit."
            )

    async def transcribe_file_slice(
        self,
        audio_path: str,
        language: str | None,
        start_seconds: float | None = None,
        end_seconds: float | None = None,
        verbatim: bool = True,
        model_variant: str | None = None,
    ) -> dict[str, Any]:
        if not is_supported_language(language):
            raise ValueError(f"Unsupported Cohere language: {language}")
        resolved = self.validate_audio_path(audio_path)
        self.validate_slice(start_seconds, end_seconds)

        async with self._semaphore:
            self._switch_model_if_needed(model_variant)
            loop = asyncio.get_running_loop()
            if self.backend.backend_name == "mock" and Path(resolved).read_bytes().startswith(b"fake"):
                pcm = b"mock-pcm"
            else:
                pcm = await loop.run_in_executor(
                    None,
                    _decode_slice_to_wav_bytes,
                    resolved,
                    start_seconds,
                    end_seconds,
                    self.ffmpeg_binary,
                )
            return await loop.run_in_executor(
                None,
                self.backend.transcribe_pcm,
                pcm,
                16000,
                language,
                verbatim,
            )

    async def transcribe_uploaded_bytes(
        self,
        audio_bytes: bytes,
        suffix: str,
        language: str | None,
        verbatim: bool = True,
        model_variant: str | None = None,
    ) -> dict[str, Any]:
        if not is_supported_language(language):
            raise ValueError(f"Unsupported Cohere language: {language}")
        async with self._semaphore:
            self._switch_model_if_needed(model_variant)
            loop = asyncio.get_running_loop()
            if self.backend.backend_name == "mock":
                return await loop.run_in_executor(
                    None,
                    self.backend.transcribe_pcm,
                    audio_bytes,
                    16000,
                    language,
                    verbatim,
                )

            def _run() -> dict[str, Any]:
                tmp_path = _write_temp_file_closed(audio_bytes, suffix)
                try:
                    pcm = _decode_slice_to_wav_bytes(tmp_path, None, None, self.ffmpeg_binary)
                finally:
                    try:
                        os.unlink(tmp_path)
                    except OSError:
                        pass
                return self.backend.transcribe_pcm(pcm, 16000, language, verbatim)

            return await loop.run_in_executor(None, _run)
