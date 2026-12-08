"""FastAPI HTTP server for the local Cohere Transcribe 2 ASR & NLP sidecar."""

from __future__ import annotations

import hmac
import os
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Any

from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from fastapi.concurrency import run_in_threadpool
from pydantic import BaseModel, Field

from . import __version__
from .languages import COHERE_LANGUAGES
from .nlp import prepare_cues
from .transcriber import MODEL_IDS, CohereTranscriberService

MAX_UPLOAD_BYTES = 50 * 1024 * 1024
ALLOWED_UPLOAD_SUFFIXES = {".wav", ".m4a", ".mp3", ".webm", ".ogg", ".flac", ".mp4"}


class TranscribePathRequest(BaseModel):
    audio_path: str = Field(..., min_length=1, max_length=2048)
    language: str | None = Field(default="auto")
    start_seconds: float | None = Field(default=None, ge=0.0)
    end_seconds: float | None = Field(default=None, gt=0.0)
    verbatim: bool = True
    model: str | None = Field(default=None, min_length=1, max_length=64)


class SliceItem(BaseModel):
    chunk_index: int = Field(..., ge=0)
    start_seconds: float = Field(..., ge=0.0)
    end_seconds: float = Field(..., gt=0.0)


class TranscribeBatchRequest(BaseModel):
    audio_path: str = Field(..., min_length=1, max_length=2048)
    language: str | None = Field(default="auto")
    slices: list[SliceItem] = Field(..., min_length=1, max_length=128)
    verbatim: bool = True
    model: str | None = Field(default=None, min_length=1, max_length=64)


class NlpPrepareRequest(BaseModel):
    source_language: str | None = Field(default=None, min_length=2, max_length=16)
    language: str | None = Field(default=None, min_length=2, max_length=16)
    include_romanization: bool = False
    cues: list[dict[str, Any]] = Field(..., min_length=1, max_length=250)


def create_app(service: CohereTranscriberService | None = None, auth_token: str | None = None) -> FastAPI:
    expected_token = auth_token if auth_token is not None else os.environ.get("COHERE_ASR_TOKEN", "").strip()
    transcriber = service or CohereTranscriberService(
        model_variant=os.environ.get("SUBTITLE_COHERE_MODEL", "cohere-transcribe-2.0-nano"),
        requested_backend=os.environ.get("SUBTITLE_COHERE_BACKEND", "auto"),
        allowed_audio_root=os.environ.get("SUBTITLE_AUDIO_TEMP_DIR") or None,
        ffmpeg_binary=os.environ.get("FFMPEG_BINARY", "ffmpeg"),
    )

    @asynccontextmanager
    async def lifespan(_app: FastAPI):
        if os.environ.get("COHERE_ASR_PRELOAD", "false").lower() in ("1", "true", "yes"):
            transcriber.ensure_loaded()
        yield

    app = FastAPI(title="Cohere Transcribe 2 Local Sidecar", version=__version__, lifespan=lifespan)

    def require_auth(authorization: str | None = Header(default=None)) -> None:
        if not expected_token:
            return
        if not authorization or not authorization.startswith("Bearer "):
            raise HTTPException(status_code=401, detail="Missing bearer token.")
        provided = authorization[7:].strip()
        if not hmac.compare_digest(provided.encode("utf-8"), expected_token.encode("utf-8")):
            raise HTTPException(status_code=401, detail="Invalid bearer token.")

    def _map_runtime_error(exc: RuntimeError) -> HTTPException:
        if getattr(transcriber.backend, "reason", None) is not None or not transcriber.backend.loaded:
            return HTTPException(status_code=503, detail=str(exc))
        return HTTPException(status_code=502, detail=str(exc))

    @app.get("/health")
    async def health() -> dict[str, Any]:
        unconfigured_reason = getattr(transcriber.backend, "reason", None)
        model_source = getattr(transcriber.backend, "model_source", None)
        return {
            "ok": unconfigured_reason is None,
            "loaded": transcriber.backend.loaded,
            "model": transcriber.model_variant,
            "repoId": MODEL_IDS.get(transcriber.model_variant),
            **({"modelSource": model_source} if model_source else {}),
            "backend": transcriber.backend.backend_name,
            "device": transcriber.backend.device_name,
            "languages": list(COHERE_LANGUAGES.keys()),
            "version": __version__,
            **({"error": unconfigured_reason} if unconfigured_reason else {}),
        }

    @app.post("/v1/transcribe", dependencies=[Depends(require_auth)])
    async def transcribe_path(body: TranscribePathRequest) -> dict[str, Any]:
        try:
            return await transcriber.transcribe_file_slice(
                audio_path=body.audio_path,
                language=body.language,
                start_seconds=body.start_seconds,
                end_seconds=body.end_seconds,
                verbatim=body.verbatim,
                model_variant=body.model,
            )
        except PermissionError as exc:
            raise HTTPException(status_code=403, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=404, detail=str(exc)) from exc
        except ValueError as exc:
            raise HTTPException(status_code=422, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise _map_runtime_error(exc) from exc

    @app.post("/v1/transcribe/upload", dependencies=[Depends(require_auth)])
    async def transcribe_upload(
        file: UploadFile = File(...),
        language: str = Form(default="auto"),
        verbatim: bool = Form(default=True),
        model: str | None = Form(default=None),
    ) -> dict[str, Any]:
        raw = await file.read(MAX_UPLOAD_BYTES + 1)
        if not raw:
            raise HTTPException(status_code=422, detail="Uploaded audio is empty.")
        if len(raw) > MAX_UPLOAD_BYTES:
            raise HTTPException(status_code=413, detail="Uploaded audio exceeds 50 MiB limit.")
        raw_suffix = Path(file.filename or "audio.m4a").suffix.lower()
        suffix = raw_suffix if raw_suffix in ALLOWED_UPLOAD_SUFFIXES else ".bin"
        try:
            return await transcriber.transcribe_uploaded_bytes(raw, suffix, language, verbatim, model_variant=model)
        except ValueError as exc:
            raise HTTPException(status_code=422, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise _map_runtime_error(exc) from exc

    @app.post("/v1/transcribe-batch", dependencies=[Depends(require_auth)])
    async def transcribe_batch(body: TranscribeBatchRequest) -> dict[str, Any]:
        results: list[dict[str, Any]] = []
        try:
            for item in body.slices:
                payload = await transcriber.transcribe_file_slice(
                    audio_path=body.audio_path,
                    language=body.language,
                    start_seconds=item.start_seconds,
                    end_seconds=item.end_seconds,
                    verbatim=body.verbatim,
                    model_variant=body.model,
                )
                results.append({"chunk_index": item.chunk_index, "payload": payload})
        except PermissionError as exc:
            raise HTTPException(status_code=403, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=404, detail=str(exc)) from exc
        except ValueError as exc:
            raise HTTPException(status_code=422, detail=str(exc)) from exc
        except RuntimeError as exc:
            raise _map_runtime_error(exc) from exc
        return {"results": results}

    @app.post("/v1/nlp/prepare", dependencies=[Depends(require_auth)])
    async def nlp_prepare(body: NlpPrepareRequest) -> dict[str, Any]:
        source_language = body.source_language or body.language
        if not source_language:
            raise HTTPException(status_code=422, detail="source_language is required.")
        prepared = await run_in_threadpool(
            prepare_cues,
            cues=body.cues,
            source_language=source_language,
            include_romanization=body.include_romanization,
        )
        return {"cues": prepared}

    return app


app = create_app()
