"""Cohere Transcribe 2 inference engine with whole-file decode caching and GPU batching."""

from __future__ import annotations

import array
import asyncio
import gc
import importlib.util
import io
import logging
import os
import subprocess
import sys
import tempfile
import threading
import time
import wave
from collections import OrderedDict
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Callable, Protocol

from .languages import is_supported_language, to_catalog_language, to_cohere_language

logger = logging.getLogger(__name__)

MODEL_IDS: dict[str, str] = {
    "cohere-transcribe-2.0": "CohereLabs/cohere-transcribe-2.0",
    "cohere-transcribe-2.0-nano": "CohereLabs/cohere-transcribe-2.0-nano",
}

TARGET_SAMPLE_RATE: int = 16000
MAX_CHUNK_SECONDS: float = 35.0
DEFAULT_MAX_BATCH_SIZE: int = 8
DEFAULT_DECODE_CACHE_MAX_ENTRIES: int = 8
DEFAULT_DECODE_CACHE_MAX_BYTES: int = 512 * 1024 * 1024
DEFAULT_DECODE_CACHE_TTL_SECONDS: float = 600.0


def _env_int(name: str, default: int, minimum: int = 0) -> int:
    raw = os.environ.get(name, "").strip()
    if not raw:
        return default
    try:
        return max(minimum, int(raw))
    except ValueError:
        return default


def _env_float(name: str, default: float, minimum: float = 0.0) -> float:
    raw = os.environ.get(name, "").strip()
    if not raw:
        return default
    try:
        return max(minimum, float(raw))
    except ValueError:
        return default


def _env_bool(name: str, default: bool = False) -> bool:
    raw = os.environ.get(name, "").strip().lower()
    if not raw:
        return default
    if raw in ("1", "true", "yes", "on"):
        return True
    if raw in ("0", "false", "no", "off"):
        return False
    return default


def _empty_transcript(language: str | None) -> dict[str, Any]:
    is_auto_lang = language is None or language.strip().lower() in ("", "auto")
    return {
        "language_code": "auto" if is_auto_lang else to_catalog_language(language),
        "language_probability": 0.0 if is_auto_lang else 0.99,
        "words": [],
    }


def _audio_len(audio_array: Any) -> int:
    size = getattr(audio_array, "size", None)
    if isinstance(size, int):
        return size
    return len(audio_array)


def _audio_nbytes(audio_array: Any) -> int:
    nbytes = getattr(audio_array, "nbytes", None)
    if isinstance(nbytes, int):
        return nbytes
    if isinstance(audio_array, array.array):
        return len(audio_array) * audio_array.itemsize
    return len(audio_array) * 4


def _is_oom_error(exc: BaseException) -> bool:
    torch_mod = sys.modules.get("torch")
    if torch_mod is not None:
        cuda_mod = getattr(torch_mod, "cuda", None)
        oom_cls = getattr(cuda_mod, "OutOfMemoryError", None)
        if isinstance(oom_cls, type) and isinstance(exc, oom_cls):
            return True
    if isinstance(exc, (RuntimeError, MemoryError)):
        msg = str(exc).lower()
        return "out of memory" in msg or "cuda oom" in msg
    return False


def _clear_cuda_cache() -> None:
    torch_mod = sys.modules.get("torch")
    if torch_mod is None:
        return
    cuda_mod = getattr(torch_mod, "cuda", None)
    if cuda_mod is not None and getattr(cuda_mod, "is_available", lambda: False)():
        try:
            cuda_mod.empty_cache()
        except Exception:
            pass


def resolve_model_source(model_variant: str, model_dir: str | None = None) -> str:
    """Resolve a local downloaded model directory if present, else fall back to Hugging Face repo ID."""
    if model_variant not in MODEL_IDS:
        raise ValueError(f"Unknown Cohere model variant: {model_variant}")

    explicit_path = os.environ.get("COHERE_MODEL_PATH", "").strip()
    if explicit_path:
        candidate = Path(explicit_path)
        if (candidate / "config.json").is_file():
            return str(candidate)

    configured_dir = (model_dir or os.environ.get("SUBTITLE_COHERE_MODEL_DIR", "")).strip()
    if configured_dir:
        candidate = Path(configured_dir) / model_variant
        if (candidate / "config.json").is_file():
            return str(candidate)

    repo_default = Path(__file__).resolve().parents[2] / "backend" / "models" / model_variant
    if (repo_default / "config.json").is_file():
        return str(repo_default)

    return MODEL_IDS[model_variant]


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

    def unload(self) -> None: ...

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]: ...

    def transcribe_pcm_batch(
        self,
        pcm_audios: list[bytes],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]: ...

    def transcribe_array(
        self,
        audio_array: Any,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]: ...

    def transcribe_arrays_batch(
        self,
        audio_arrays: list[Any],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]: ...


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


def _float32_array_to_wav_bytes(audio_array: Any, sample_rate: int = TARGET_SAMPLE_RATE) -> bytes:
    """Encode a 1D float32 mono PCM array into 16-bit WAV bytes in memory."""
    buf = io.BytesIO()
    with wave.open(buf, "wb") as wf:
        wf.setnchannels(1)
        wf.setsampwidth(2)
        wf.setframerate(sample_rate)
        if _audio_len(audio_array) > 0:
            if importlib.util.find_spec("numpy") is not None:
                import numpy as np

                clipped = np.clip(np.asarray(audio_array, dtype=np.float32), -1.0, 1.0)
                pcm16 = (clipped * 32767.0).astype("<i2")
                wf.writeframes(pcm16.tobytes())
            else:
                pcm16 = array.array(
                    "h",
                    (max(-32768, min(32767, int(round(float(s) * 32767.0)))) for s in audio_array),
                )
                if sys.byteorder != "little":
                    pcm16.byteswap()
                wf.writeframes(pcm16.tobytes())
    return buf.getvalue()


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
    command.extend(["-i", audio_path, "-vn", "-ac", "1", "-ar", str(TARGET_SAMPLE_RATE), "-f", "wav", "pipe:1"])
    completed = subprocess.run(command, capture_output=True, check=False, timeout=60)
    if completed.returncode != 0 or not completed.stdout:
        raise RuntimeError(f"FFmpeg audio decode failed with exit code {completed.returncode}")
    return completed.stdout


def _raw_f32le_to_array(raw: bytes) -> Any:
    """Convert raw little-endian float32 PCM bytes into a writable 1D float32 array."""
    usable = len(raw) - (len(raw) % 4)
    if importlib.util.find_spec("numpy") is not None:
        import numpy as np

        if usable <= 0:
            return np.empty(0, dtype=np.float32)
        return np.frombuffer(raw, dtype="<f4", count=usable // 4).astype(np.float32, copy=True)

    pcm = array.array("f")
    if usable > 0:
        pcm.frombytes(raw[:usable])
        if sys.byteorder != "little":
            pcm.byteswap()
    return pcm


def _decode_file_with_pyav(audio_path: str, sample_rate: int = TARGET_SAMPLE_RATE) -> Any:
    """Decode an entire audio file to 16 kHz mono float32 PCM using PyAV when installed."""
    import av  # type: ignore
    import numpy as np

    resampler = av.audio.resampler.AudioResampler(format="fltp", layout="mono", rate=sample_rate)
    chunks: list[Any] = []
    with av.open(audio_path) as container:
        audio_streams = [stream for stream in container.streams if stream.type == "audio"]
        if not audio_streams:
            return np.empty(0, dtype=np.float32)
        stream = audio_streams[0]
        for frame in container.decode(stream):
            for resampled in resampler.resample(frame):
                arr = resampled.to_ndarray()
                if arr.ndim > 1:
                    arr = arr.reshape(-1)
                chunks.append(np.asarray(arr, dtype=np.float32))
        for resampled in resampler.resample(None):
            arr = resampled.to_ndarray()
            if arr.ndim > 1:
                arr = arr.reshape(-1)
            chunks.append(np.asarray(arr, dtype=np.float32))
    if not chunks:
        return np.empty(0, dtype=np.float32)
    return np.ascontiguousarray(np.concatenate(chunks), dtype=np.float32)


def _decode_file_with_ffmpeg(
    audio_path: str,
    ffmpeg_binary: str = "ffmpeg",
    sample_rate: int = TARGET_SAMPLE_RATE,
) -> Any:
    """Decode an entire audio file once to 16 kHz mono float32 PCM via a single FFmpeg pipe."""
    command: list[str] = [
        ffmpeg_binary,
        "-hide_banner",
        "-nostdin",
        "-loglevel",
        "error",
        "-i",
        audio_path,
        "-vn",
        "-ac",
        "1",
        "-ar",
        str(sample_rate),
        "-f",
        "f32le",
        "pipe:1",
    ]
    completed = subprocess.run(command, capture_output=True, check=False, timeout=180)
    if completed.returncode != 0:
        raise RuntimeError(f"FFmpeg audio decode failed with exit code {completed.returncode}")
    return _raw_f32le_to_array(completed.stdout)


def _decode_file_to_float32_array(
    audio_path: str,
    ffmpeg_binary: str = "ffmpeg",
    sample_rate: int = TARGET_SAMPLE_RATE,
) -> Any:
    """Decode an audio file once to 16 kHz mono float32 PCM (prefer PyAV if installed, else FFmpeg)."""
    if importlib.util.find_spec("av") is not None and importlib.util.find_spec("numpy") is not None:
        try:
            return _decode_file_with_pyav(audio_path, sample_rate=sample_rate)
        except Exception as exc:
            logger.debug("PyAV decode failed for %s (%s); falling back to FFmpeg", audio_path, exc)
    return _decode_file_with_ffmpeg(audio_path, ffmpeg_binary=ffmpeg_binary, sample_rate=sample_rate)


def slice_audio_array(
    audio_array: Any,
    start_seconds: float | None,
    end_seconds: float | None,
    sample_rate: int = TARGET_SAMPLE_RATE,
) -> Any:
    """Return an O(1) view of [start_seconds, end_seconds) from a decoded float32 PCM array."""
    total_samples = _audio_len(audio_array)
    start_idx = 0 if start_seconds is None else max(0, int(round(start_seconds * sample_rate)))
    end_idx = total_samples if end_seconds is None else min(total_samples, int(round(end_seconds * sample_rate)))
    if start_idx >= end_idx or start_idx >= total_samples:
        return audio_array[0:0]
    return audio_array[start_idx:end_idx]


AudioCacheKey = tuple[str, int, int]


@dataclass
class _DecodeCacheEntry:
    audio: Any
    nbytes: int
    cached_at: float


class DecodedAudioCache:
    """Thread-safe, memory- and TTL-bounded LRU cache for whole-file decoded 16 kHz mono float32 audio."""

    def __init__(
        self,
        max_entries: int | None = None,
        max_bytes: int | None = None,
        ttl_seconds: float | None = None,
        clock: Callable[[], float] | None = None,
    ) -> None:
        self.max_entries = (
            max(0, max_entries)
            if max_entries is not None
            else _env_int("COHERE_ASR_DECODE_CACHE_MAX_ENTRIES", DEFAULT_DECODE_CACHE_MAX_ENTRIES)
        )
        if max_bytes is not None:
            self.max_bytes = max(0, max_bytes)
        else:
            default_mb = DEFAULT_DECODE_CACHE_MAX_BYTES // (1024 * 1024)
            self.max_bytes = _env_int("COHERE_ASR_DECODE_CACHE_MAX_MB", default_mb) * 1024 * 1024
        self.ttl_seconds = (
            max(0.0, ttl_seconds)
            if ttl_seconds is not None
            else _env_float("COHERE_ASR_DECODE_CACHE_TTL_SECONDS", DEFAULT_DECODE_CACHE_TTL_SECONDS)
        )
        self._clock = clock or time.monotonic
        self._lock = threading.Lock()
        self._entries: OrderedDict[AudioCacheKey, _DecodeCacheEntry] = OrderedDict()
        self._total_bytes: int = 0
        self._inflight: dict[AudioCacheKey, threading.Event] = {}
        self.hits: int = 0
        self.misses: int = 0
        self.evictions: int = 0

    def _prune_expired_locked(self, now: float) -> None:
        if self.ttl_seconds <= 0.0 or not self._entries:
            return
        expired_keys = [
            key
            for key, entry in self._entries.items()
            if (now - entry.cached_at) >= self.ttl_seconds
        ]
        for key in expired_keys:
            entry = self._entries.pop(key)
            self._total_bytes -= entry.nbytes
            self.evictions += 1

    def _put_locked(self, key: AudioCacheKey, audio: Any, now: float) -> None:
        if self.max_entries <= 0 or self.max_bytes <= 0:
            return
        nbytes = _audio_nbytes(audio)
        if nbytes > self.max_bytes:
            return

        # Evict any stale mtime/size revisions for the same resolved path.
        path_norm = os.path.normcase(key[0])
        stale_keys = [
            existing_key
            for existing_key in self._entries
            if existing_key != key and os.path.normcase(existing_key[0]) == path_norm
        ]
        for stale_key in stale_keys:
            old = self._entries.pop(stale_key)
            self._total_bytes -= old.nbytes
            self.evictions += 1

        if key in self._entries:
            old = self._entries.pop(key)
            self._total_bytes -= old.nbytes

        while self._entries and (
            len(self._entries) >= self.max_entries or (self._total_bytes + nbytes) > self.max_bytes
        ):
            _evicted_key, evicted = self._entries.popitem(last=False)
            self._total_bytes -= evicted.nbytes
            self.evictions += 1

        self._entries[key] = _DecodeCacheEntry(audio=audio, nbytes=nbytes, cached_at=now)
        self._total_bytes += nbytes

    def get_or_decode(self, resolved_path: str, decoder: Callable[[str], Any]) -> Any:
        """Return cached decoded PCM for `(resolved_path, st_mtime_ns, st_size)` or decode once."""
        stat = os.stat(resolved_path)
        key: AudioCacheKey = (resolved_path, stat.st_mtime_ns, stat.st_size)

        while True:
            wait_event: threading.Event | None = None
            with self._lock:
                now = self._clock()
                self._prune_expired_locked(now)
                entry = self._entries.get(key)
                if entry is not None:
                    self._entries.move_to_end(key)
                    self.hits += 1
                    return entry.audio
                wait_event = self._inflight.get(key)
                if wait_event is None:
                    self.misses += 1
                    inflight_event = threading.Event()
                    self._inflight[key] = inflight_event

            if wait_event is not None:
                wait_event.wait()
                continue

            try:
                audio = decoder(resolved_path)
            except BaseException:
                with self._lock:
                    event = self._inflight.pop(key, None)
                    if event is not None:
                        event.set()
                raise

            with self._lock:
                self._put_locked(key, audio, self._clock())
                event = self._inflight.pop(key, None)
                if event is not None:
                    event.set()
            return audio

    def evict(self, audio_path: str | None = None) -> int:
        """Evict cached entries for one audio path or clear the entire cache."""
        with self._lock:
            if audio_path is None:
                removed = len(self._entries)
                self._entries.clear()
                self._total_bytes = 0
                self.evictions += removed
                return removed

            target_norm = os.path.normcase(os.path.realpath(audio_path))
            matching = [key for key in self._entries if os.path.normcase(key[0]) == target_norm]
            for key in matching:
                entry = self._entries.pop(key)
                self._total_bytes -= entry.nbytes
                self.evictions += 1
            return len(matching)

    def stats(self) -> dict[str, int]:
        with self._lock:
            self._prune_expired_locked(self._clock())
            return {
                "entries": len(self._entries),
                "total_bytes": self._total_bytes,
                "hits": self.hits,
                "misses": self.misses,
                "evictions": self.evictions,
            }


class MockCohereBackend:
    """Deterministic in-memory backend for unit/integration tests without model weights."""

    backend_name = "mock"
    device_name = "cpu"
    loaded = True
    max_batch_size = DEFAULT_MAX_BATCH_SIZE

    def __init__(self, model_variant: str = "cohere-transcribe-2.0-nano") -> None:
        self.model_variant = model_variant
        self.loaded = True

    def load(self) -> None:
        self.loaded = True

    def unload(self) -> None:
        self.loaded = False

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        if not self.loaded:
            self.load()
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

    def transcribe_pcm_batch(
        self,
        pcm_audios: list[bytes],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        return [self.transcribe_pcm(pcm, sample_rate, language, verbatim) for pcm in pcm_audios]

    def transcribe_array(
        self,
        audio_array: Any,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        if not self.loaded:
            self.load()
        if audio_array is not None and _audio_len(audio_array) == 0:
            return _empty_transcript(language)
        return self.transcribe_pcm(b"mock-pcm", sample_rate, language, verbatim)

    def transcribe_arrays_batch(
        self,
        audio_arrays: list[Any],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        return [self.transcribe_array(arr, sample_rate, language, verbatim) for arr in audio_arrays]


class TransformersCohereBackend:
    """Hugging Face Transformers inference backend for Cohere Transcribe 2 with GPU batching."""

    backend_name = "torch"

    def __init__(
        self,
        model_variant: str,
        model_dir: str | None = None,
        max_batch_size: int | None = None,
        torch_compile: bool | None = None,
    ) -> None:
        self.model_variant = model_variant
        self.repo_id = MODEL_IDS[model_variant]
        self.model_source = resolve_model_source(model_variant, model_dir=model_dir)
        self.max_batch_size = (
            max(1, max_batch_size)
            if max_batch_size is not None
            else _env_int("COHERE_ASR_BATCH_SIZE", DEFAULT_MAX_BATCH_SIZE, minimum=1)
        )
        self.torch_compile = (
            torch_compile
            if torch_compile is not None
            else _env_bool("COHERE_ASR_TORCH_COMPILE", False)
        )
        self.device_name = "cpu"
        self.loaded = False
        self._processor: Any = None
        self._model: Any = None

    def load(self) -> None:
        if self.loaded:
            return
        import torch
        from transformers import AutoModelForSpeechSeq2Seq, AutoProcessor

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

        self._processor = AutoProcessor.from_pretrained(self.model_source)
        self._model = AutoModelForSpeechSeq2Seq.from_pretrained(self.model_source, dtype=dtype).to(device)
        self._model.eval()
        if self.torch_compile and hasattr(torch, "compile"):
            try:
                self._model = torch.compile(self._model)
            except Exception as exc:
                logger.warning("COHERE_ASR_TORCH_COMPILE failed; continuing in eager mode: %s", exc)
        self.loaded = True

    def unload(self) -> None:
        self._model = None
        self._processor = None
        self.loaded = False
        gc.collect()
        _clear_cuda_cache()

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        audio_array, decoded_rate = _wav_bytes_to_float32_array(pcm_audio)
        return self.transcribe_array(audio_array, decoded_rate, language, verbatim)

    def transcribe_pcm_batch(
        self,
        pcm_audios: list[bytes],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        if not pcm_audios:
            return []
        arrays: list[Any] = []
        decoded_rate = sample_rate
        for pcm in pcm_audios:
            arr, rate = _wav_bytes_to_float32_array(pcm)
            arrays.append(arr)
            decoded_rate = rate
        return self.transcribe_arrays_batch(arrays, decoded_rate, language, verbatim)

    def transcribe_array(
        self,
        audio_array: Any,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        return self.transcribe_arrays_batch([audio_array], sample_rate, language, verbatim)[0]

    def transcribe_arrays_batch(
        self,
        audio_arrays: list[Any],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        if not audio_arrays:
            return []
        if not self.loaded:
            self.load()

        results: list[dict[str, Any]] = [_empty_transcript(language) for _ in audio_arrays]
        non_empty = [(idx, arr) for idx, arr in enumerate(audio_arrays) if _audio_len(arr) > 0]
        if not non_empty:
            return results

        # When splitting across multiple GPU sub-batches, group by length to minimize padding waste.
        if len(non_empty) > self.max_batch_size:
            non_empty = sorted(non_empty, key=lambda pair: _audio_len(pair[1]))

        for start in range(0, len(non_empty), self.max_batch_size):
            chunk = non_empty[start : start + self.max_batch_size]
            sub_arrays = [arr for _, arr in chunk]
            sub_results = self._transcribe_subbatch_oom_safe(sub_arrays, language, verbatim)
            for (orig_idx, _), payload in zip(chunk, sub_results):
                results[orig_idx] = payload

        return results

    def _transcribe_subbatch_oom_safe(
        self,
        batch_arrays: list[Any],
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        try:
            return self._transcribe_subbatch(batch_arrays, language, verbatim)
        except Exception as exc:
            if not _is_oom_error(exc):
                raise
            _clear_cuda_cache()
            if len(batch_arrays) <= 1:
                raise
            mid = len(batch_arrays) // 2
            logger.warning(
                "CUDA OOM on batch of %d slices; retrying as %d + %d",
                len(batch_arrays),
                mid,
                len(batch_arrays) - mid,
            )
            left = self._transcribe_subbatch_oom_safe(batch_arrays[:mid], language, verbatim)
            right = self._transcribe_subbatch_oom_safe(batch_arrays[mid:], language, verbatim)
            return left + right

    def _transcribe_subbatch(
        self,
        batch_arrays: list[Any],
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        import torch

        cohere_lang = to_cohere_language(language)
        transcript_mode = "verbatim" if verbatim else "clean"
        audio_input: Any = batch_arrays[0] if len(batch_arrays) == 1 else batch_arrays
        inputs = self._processor.apply_transcription_request(
            audio_input,
            language=cohere_lang,
            transcript_mode=transcript_mode,
        )
        if hasattr(inputs, "to"):
            inputs = inputs.to(self._model.device, dtype=self._model.dtype)

        with torch.inference_mode():
            outputs = self._model.generate(**inputs, return_alignment_logits=True)

        sequences = getattr(outputs, "sequences", outputs)
        transcripts = self._processor.decode(sequences, skip_special_tokens=True)
        if isinstance(transcripts, str):
            transcripts = [transcripts]
        if not any(isinstance(text, str) and text.strip() for text in transcripts):
            return [_empty_transcript(language) for _ in batch_arrays]

        aligned = self._processor.align_word_timestamps(
            transcripts,
            outputs.alignment_logits,
            inputs["attention_mask"],
            language=cohere_lang,
            audio_chunk_index=inputs.get("audio_chunk_index"),
        )
        aligned_list = aligned if isinstance(aligned, list) else [aligned]
        if len(aligned_list) != len(batch_arrays):
            raise RuntimeError(
                f"Cohere alignment returned {len(aligned_list)} items for batch of {len(batch_arrays)} slices."
            )
        return [normalize_cohere_output(item, fallback_language=language) for item in aligned_list]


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

    def unload(self) -> None:
        if isinstance(self._engine, TransformersCohereBackend):
            self._engine.unload()
        self._engine = None
        self.loaded = False
        gc.collect()
        _clear_cuda_cache()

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

    def transcribe_pcm_batch(
        self,
        pcm_audios: list[bytes],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        if not pcm_audios:
            return []
        if not self.loaded:
            self.load()
        if isinstance(self._engine, TransformersCohereBackend):
            return self._engine.transcribe_pcm_batch(pcm_audios, sample_rate, language, verbatim)
        return [self.transcribe_pcm(pcm, sample_rate, language, verbatim) for pcm in pcm_audios]

    def transcribe_array(
        self,
        audio_array: Any,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        if _audio_len(audio_array) == 0:
            return _empty_transcript(language)
        if not self.loaded:
            self.load()
        if isinstance(self._engine, TransformersCohereBackend):
            return self._engine.transcribe_array(audio_array, sample_rate, language, verbatim)
        wav_bytes = _float32_array_to_wav_bytes(audio_array, sample_rate=sample_rate)
        return self.transcribe_pcm(wav_bytes, sample_rate, language, verbatim)

    def transcribe_arrays_batch(
        self,
        audio_arrays: list[Any],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        if not audio_arrays:
            return []
        if not self.loaded:
            self.load()
        if isinstance(self._engine, TransformersCohereBackend):
            return self._engine.transcribe_arrays_batch(audio_arrays, sample_rate, language, verbatim)
        return [self.transcribe_array(arr, sample_rate, language, verbatim) for arr in audio_arrays]


def _infer_language_from_text(text: str) -> str | None:
    """Infer non-Latin script language when Cohere auto mode omits an explicit language tag."""
    kana = 0
    hangul = 0
    arabic = 0
    greek = 0
    han = 0
    for ch in text:
        code = ord(ch)
        if 0x3040 <= code <= 0x30FF:
            kana += 1
        elif 0xAC00 <= code <= 0xD7AF or 0x1100 <= code <= 0x11FF:
            hangul += 1
        elif 0x0600 <= code <= 0x06FF or 0x0750 <= code <= 0x077F or 0x08A0 <= code <= 0x08FF:
            arabic += 1
        elif 0x0370 <= code <= 0x03FF:
            greek += 1
        elif 0x4E00 <= code <= 0x9FFF or 0x3400 <= code <= 0x4DBF:
            han += 1

    if kana > 0:
        return "jpn"
    best_lang, best_count = max(
        (("kor", hangul), ("ara", arabic), ("ell", greek), ("cmn", han)),
        key=lambda item: item[1],
    )
    return best_lang if best_count > 0 else None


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
    if not detected and words:
        detected = _infer_language_from_text(" ".join(w["text"] for w in words))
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

    def unload(self) -> None:
        self.loaded = False

    def transcribe_pcm(
        self,
        pcm_audio: bytes,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        raise RuntimeError(self.reason)

    def transcribe_pcm_batch(
        self,
        pcm_audios: list[bytes],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        raise RuntimeError(self.reason)

    def transcribe_array(
        self,
        audio_array: Any,
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> dict[str, Any]:
        raise RuntimeError(self.reason)

    def transcribe_arrays_batch(
        self,
        audio_arrays: list[Any],
        sample_rate: int,
        language: str | None,
        verbatim: bool,
    ) -> list[dict[str, Any]]:
        raise RuntimeError(self.reason)


class CohereTranscriberService:
    """Thread-safe/async-safe wrapper owning one hot model, decode cache, and path & slice invariants."""

    def __init__(
        self,
        model_variant: str = "cohere-transcribe-2.0-nano",
        requested_backend: str = "auto",
        allowed_audio_root: str | None = None,
        ffmpeg_binary: str = "ffmpeg",
        decode_cache: DecodedAudioCache | None = None,
        idle_unload_seconds: float | None = None,
        clock: Callable[[], float] | None = None,
    ) -> None:
        self.model_variant = model_variant
        self.requested_backend = requested_backend
        self.allowed_audio_root = (
            os.path.realpath(allowed_audio_root) if allowed_audio_root else None
        )
        self.ffmpeg_binary = ffmpeg_binary
        self.decode_cache = decode_cache if decode_cache is not None else DecodedAudioCache()
        self.idle_unload_seconds: float = (
            max(0.0, float(idle_unload_seconds))
            if idle_unload_seconds is not None
            else _env_float("COHERE_ASR_IDLE_UNLOAD_SECONDS", 0.0, minimum=0.0)
        )
        self._clock = clock or time.monotonic
        try:
            self.backend: CohereBackend = select_backend(model_variant, requested_backend)
        except RuntimeError as exc:
            self.backend = UnconfiguredBackend(str(exc))
        self.last_used_at: float | None = self._clock() if self.backend.loaded else None
        self._semaphore = asyncio.Semaphore(1)

    def ensure_loaded(self) -> None:
        self.backend.load()
        self.last_used_at = self._clock()

    def unload(self) -> None:
        self.backend.unload()
        self.decode_cache.evict(None)
        self.last_used_at = None

    async def load_model(self, model_variant: str | None = None) -> None:
        if model_variant and model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        loop = asyncio.get_running_loop()
        async with self._semaphore:
            def _do_load() -> None:
                self._switch_model_if_needed(model_variant)
                self.backend.load()

            await loop.run_in_executor(None, _do_load)
            self.last_used_at = self._clock()

    async def unload_model(self) -> None:
        loop = asyncio.get_running_loop()
        async with self._semaphore:
            await loop.run_in_executor(None, self.unload)

    async def unload_if_idle(self) -> bool:
        if self.idle_unload_seconds <= 0.0:
            return False
        if self._semaphore.locked():
            return False
        if not self.backend.loaded or self.last_used_at is None:
            return False
        if (self._clock() - self.last_used_at) < self.idle_unload_seconds:
            return False

        loop = asyncio.get_running_loop()
        async with self._semaphore:
            if (
                self.idle_unload_seconds <= 0.0
                or not self.backend.loaded
                or self.last_used_at is None
                or (self._clock() - self.last_used_at) < self.idle_unload_seconds
            ):
                return False
            await loop.run_in_executor(None, self.unload)
            return True

    def evict_decoded_audio(self, audio_path: str | None = None) -> int:
        return self.decode_cache.evict(audio_path)

    def _switch_model_if_needed(self, model_variant: str | None) -> None:
        if not model_variant or model_variant == self.model_variant:
            return
        if model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        self.backend.unload()
        self.last_used_at = None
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

    def _is_mock_fake_file(self, resolved: str) -> bool:
        if self.backend.backend_name != "mock":
            return False
        with open(resolved, "rb") as fh:
            return fh.read(4) == b"fake"

    def _load_decoded_audio(self, resolved: str) -> Any:
        return self.decode_cache.get_or_decode(
            resolved,
            lambda path: _decode_file_to_float32_array(
                path,
                ffmpeg_binary=self.ffmpeg_binary,
                sample_rate=TARGET_SAMPLE_RATE,
            ),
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
        if model_variant and model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        resolved = self.validate_audio_path(audio_path)
        self.validate_slice(start_seconds, end_seconds)

        loop = asyncio.get_running_loop()
        if self._is_mock_fake_file(resolved):
            slice_audio: Any = None
        else:
            # Decode whole file once into LRU cache and slice in RAM outside the GPU semaphore.
            full_audio = await loop.run_in_executor(None, self._load_decoded_audio, resolved)
            slice_audio = slice_audio_array(full_audio, start_seconds, end_seconds, TARGET_SAMPLE_RATE)

        async with self._semaphore:
            def _run() -> dict[str, Any]:
                self._switch_model_if_needed(model_variant)
                if slice_audio is None:
                    return self.backend.transcribe_pcm(
                        b"mock-pcm",
                        TARGET_SAMPLE_RATE,
                        language,
                        verbatim,
                    )
                return self.backend.transcribe_array(
                    slice_audio,
                    TARGET_SAMPLE_RATE,
                    language,
                    verbatim,
                )

            try:
                return await loop.run_in_executor(None, _run)
            finally:
                if self.backend.loaded:
                    self.last_used_at = self._clock()

    async def transcribe_file_batch(
        self,
        audio_path: str,
        language: str | None,
        slices: list[tuple[int, float, float]],
        verbatim: bool = True,
        model_variant: str | None = None,
    ) -> list[dict[str, Any]]:
        if not is_supported_language(language):
            raise ValueError(f"Unsupported Cohere language: {language}")
        if model_variant and model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        if not slices:
            return []
        resolved = self.validate_audio_path(audio_path)
        for _chunk_index, start_seconds, end_seconds in slices:
            self.validate_slice(start_seconds, end_seconds)

        loop = asyncio.get_running_loop()
        if self._is_mock_fake_file(resolved):
            slice_arrays: list[Any] | None = None
        else:
            full_audio = await loop.run_in_executor(None, self._load_decoded_audio, resolved)
            slice_arrays = [
                slice_audio_array(full_audio, start_seconds, end_seconds, TARGET_SAMPLE_RATE)
                for _chunk_index, start_seconds, end_seconds in slices
            ]

        async with self._semaphore:
            def _run_batch() -> list[dict[str, Any]]:
                self._switch_model_if_needed(model_variant)
                if slice_arrays is None:
                    return self.backend.transcribe_pcm_batch(
                        [b"mock-pcm"] * len(slices),
                        TARGET_SAMPLE_RATE,
                        language,
                        verbatim,
                    )
                return self.backend.transcribe_arrays_batch(
                    slice_arrays,
                    TARGET_SAMPLE_RATE,
                    language,
                    verbatim,
                )

            try:
                payloads = await loop.run_in_executor(None, _run_batch)
            finally:
                if self.backend.loaded:
                    self.last_used_at = self._clock()

        return [
            {"chunk_index": chunk_index, "payload": payload}
            for (chunk_index, _start, _end), payload in zip(slices, payloads)
        ]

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
        if model_variant and model_variant not in MODEL_IDS:
            raise ValueError(f"Unknown Cohere model variant: {model_variant}")
        loop = asyncio.get_running_loop()
        if self.backend.backend_name == "mock":
            async with self._semaphore:
                def _run_mock() -> dict[str, Any]:
                    self._switch_model_if_needed(model_variant)
                    return self.backend.transcribe_pcm(
                        audio_bytes,
                        TARGET_SAMPLE_RATE,
                        language,
                        verbatim,
                    )

                try:
                    return await loop.run_in_executor(None, _run_mock)
                finally:
                    if self.backend.loaded:
                        self.last_used_at = self._clock()

        def _decode_upload() -> Any:
            tmp_path = _write_temp_file_closed(audio_bytes, suffix)
            try:
                return _decode_file_to_float32_array(
                    tmp_path,
                    ffmpeg_binary=self.ffmpeg_binary,
                    sample_rate=TARGET_SAMPLE_RATE,
                )
            finally:
                try:
                    os.unlink(tmp_path)
                except OSError:
                    pass

        audio_array = await loop.run_in_executor(None, _decode_upload)
        async with self._semaphore:
            def _run_upload() -> dict[str, Any]:
                self._switch_model_if_needed(model_variant)
                return self.backend.transcribe_array(
                    audio_array,
                    TARGET_SAMPLE_RATE,
                    language,
                    verbatim,
                )

            try:
                return await loop.run_in_executor(None, _run_upload)
            finally:
                if self.backend.loaded:
                    self.last_used_at = self._clock()
