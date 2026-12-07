FROM python:3.11-slim

WORKDIR /srv/asr-cohere

RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*

COPY pyproject.toml ./
COPY cohere_asr ./cohere_asr

ARG COHERE_ASR_EXTRAS=onnx,nlp
RUN pip install --no-cache-dir ".[${COHERE_ASR_EXTRAS}]"

ENV COHERE_ASR_PRELOAD=false \
    SUBTITLE_COHERE_MODEL=cohere-transcribe-2.0-nano \
    SUBTITLE_COHERE_BACKEND=auto

EXPOSE 8787

CMD ["uvicorn", "cohere_asr.server:app", "--host", "0.0.0.0", "--port", "8787", "--workers", "1"]
