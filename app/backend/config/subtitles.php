<?php

return [
    'creator_captions' => (bool) env('SUBTITLE_CREATOR_CAPTIONS', false),
    'translation_context' => [
        'enabled' => (bool) env('SUBTITLE_FULL_TRANSCRIPT_CONTEXT', true),
        'max_characters' => (int) env('SUBTITLE_FULL_TRANSCRIPT_MAX_CHARACTERS', 60000),
    ],

    'queue' => [
        'connection' => env('SUBTITLE_QUEUE_CONNECTION', 'redis'),
        // Used only when the main connection is Redis; other drivers share one connection.
        'batch_connection' => env('SUBTITLE_BATCH_QUEUE_CONNECTION', 'redis-batch'),
        'stale_preparing_seconds' => (int) env('SUBTITLE_STALE_PREPARING_SECONDS', 60),
        'worker_timeout_seconds' => (int) env('SUBTITLE_WORKER_TIMEOUT_SECONDS', 1320),
        // Batch jobs time out within 300s; stay below the batch connection's retry_after (360s).
        'batch_worker_timeout_seconds' => (int) env('SUBTITLE_BATCH_WORKER_TIMEOUT_SECONDS', 330),
        'generation_name' => env('SUBTITLE_GENERATION_QUEUE', 'subtitle-generation'),
        'batch_name' => env('SUBTITLE_BATCH_QUEUE', 'subtitle-batch'),
        'generation_workers' => (int) env('SUBTITLE_GENERATION_WORKERS', 32),
        'batch_workers' => (int) env('SUBTITLE_BATCH_WORKERS', 64),
    ],

    'tracing' => [
        'slow_queue_wait_ms' => (int) env('SUBTITLE_TRACE_SLOW_QUEUE_WAIT_MS', 30000),
        'slow_stage_ms' => (int) env('SUBTITLE_TRACE_SLOW_STAGE_MS', 120000),
        // subtitles:prune-expired deletes older trace events daily. <= 0 keeps
        // them until their job is deleted.
        'event_retention_days' => (int) env('SUBTITLE_TRACE_EVENT_RETENTION_DAYS', 30),
    ],

    'youtube' => [
        'direct_download' => (bool) env('SUBTITLE_YOUTUBE_DIRECT_DOWNLOAD', true),
        'opening_first' => (bool) env('SUBTITLE_YOUTUBE_OPENING_FIRST', true),
        'binary' => env('YOUTUBE_AUDIO_BINARY', 'yt-dlp'),
        'metadata_timeout_seconds' => (int) env('YOUTUBE_METADATA_TIMEOUT_SECONDS', 60),
        'download_timeout_seconds' => (int) env('YOUTUBE_AUDIO_DOWNLOAD_TIMEOUT_SECONDS', 600),
        'temp_directory' => storage_path('app/private/audio-processing'),
    ],

    'prefetch' => [
        'enabled' => (bool) env('SUBTITLE_PREFETCH_ENABLED', true),
        'ttl_seconds' => (int) env('SUBTITLE_PREFETCH_TTL_SECONDS', 600),
        'opening_seconds' => (int) env('SUBTITLE_PREFETCH_OPENING_SECONDS', 6),
        'local_audio_enabled' => (bool) env('SUBTITLE_PREFETCH_LOCAL_AUDIO', true),
        'local_chunk0_enabled' => (bool) env('SUBTITLE_PREFETCH_LOCAL_CHUNK0', true),
        'max_audio_files' => max(1, (int) env('SUBTITLE_PREFETCH_MAX_AUDIO_FILES', 3)),
    ],

    'caption_fast_path' => [
        'enabled' => (bool) env('SUBTITLE_CAPTION_FAST_PATH', true),
        'max_vtt_bytes' => (int) env('SUBTITLE_CAPTION_FAST_PATH_MAX_VTT_BYTES', 524288),
    ],

    'audio_preparation' => [
        'direct_chunks' => (bool) env('SUBTITLE_AUDIO_DIRECT_CHUNKS', true),
        'inline_direct_optimization' => (bool) env('SUBTITLE_AUDIO_INLINE_DIRECT_OPTIMIZATION', true),
        'stream_copy_m4a_chunks' => (bool) env('SUBTITLE_AUDIO_STREAM_COPY_M4A_CHUNKS', false),
        'ffmpeg_binary' => env('FFMPEG_BINARY', 'ffmpeg'),
        'ffmpeg_timeout_seconds' => (int) env('SUBTITLE_AUDIO_PREP_FFMPEG_TIMEOUT_SECONDS', 600),
    ],

    'streaming' => [
        'sse_redis_pubsub' => (bool) env('SUBTITLE_SSE_REDIS_PUBSUB', true),
    ],

    'two_speed' => [
        'enabled' => (bool) env('SUBTITLE_TWO_SPEED_ENABLED', true),
        'refinement_enabled' => (bool) env('SUBTITLE_TWO_SPEED_REFINEMENT_ENABLED', true),
        'refinement_batch_max_cues' => (int) env('SUBTITLE_TWO_SPEED_REFINEMENT_BATCH_MAX_CUES', 25),
        'sidecar_nlp_enabled' => (bool) env('SUBTITLE_SIDECAR_NLP_ENABLED', true),
        'local_translator' => [
            'enabled' => (bool) env('SUBTITLE_LOCAL_FAST_TRANSLATION', false),
            'url' => env('SUBTITLE_LOCAL_FAST_TRANSLATION_URL', 'http://127.0.0.1:8788/v1'),
            'model' => env('SUBTITLE_LOCAL_FAST_TRANSLATION_MODEL', 'Qwen3-1.7B-Q4_K_M'),
            'timeout_seconds' => (int) env('SUBTITLE_LOCAL_FAST_TRANSLATION_TIMEOUT_SECONDS', 30),
            'max_inflight' => (int) env('SUBTITLE_LOCAL_FAST_TRANSLATION_MAX_INFLIGHT', 2),
            'disable_thinking' => (bool) env('SUBTITLE_LOCAL_FAST_TRANSLATION_DISABLE_THINKING', true),
        ],
        'local_hy_translator' => [
            'enabled' => (bool) env('SUBTITLE_LOCAL_HY_TRANSLATION', false),
            'url' => env('SUBTITLE_LOCAL_HY_TRANSLATION_URL', 'http://127.0.0.1:8789/v1'),
            'model' => env('SUBTITLE_LOCAL_HY_TRANSLATION_MODEL', 'Hy-MT3-1.8B-Q4_K_M'),
            'timeout_seconds' => (int) env('SUBTITLE_LOCAL_HY_TRANSLATION_TIMEOUT_SECONDS', 30),
            'max_inflight' => (int) env('SUBTITLE_LOCAL_HY_TRANSLATION_MAX_INFLIGHT', 2),
            'disable_thinking' => (bool) env('SUBTITLE_LOCAL_HY_TRANSLATION_DISABLE_THINKING', false),
        ],
    ],

    'hot_path' => [
        'enabled' => (bool) env('SUBTITLE_HOT_PATH_STREAMING', true),
        'max_duration_seconds' => (int) env('SUBTITLE_HOT_PATH_MAX_DURATION_SECONDS', 1800),
    ],

    // Transcripts are cached per video and shared across users: they derive
    // only from public YouTube audio plus the requested source language, and
    // the cache row carries no user data. The key includes the transcription
    // model id, so model upgrades invalidate old rows. ttl_days <= 0 disables
    // the cache entirely (reads and writes) -- the rollback switch.
    'transcript_cache' => [
        'ttl_days' => (int) env('SUBTITLE_TRANSCRIPT_CACHE_TTL_DAYS', 30),
    ],

    'transcription' => [
        'provider' => env('SUBTITLE_TRANSCRIPTION_PROVIDER', 'elevenlabs'),
        // Compare with upload on representative audio before changing the default.
        'ingestion_mode' => env('SUBTITLE_TRANSCRIPTION_INGESTION_MODE', 'upload'),
        'timeout_seconds' => (int) env('ELEVENLABS_TRANSCRIPTION_TIMEOUT_SECONDS', 600),
        // Long audio is split into overlapping chunks transcribed in
        // parallel, dropping the transcribing ceiling from the full audio
        // length to the longest chunk. Chunks extend overlap_seconds past
        // each boundary on both sides so boundary words are heard whole by a
        // neighbouring chunk; the merger keeps each word once by timestamp
        // midpoint. Chunk count grows with video length.
        'chunking' => [
            'first_seconds' => (int) env('SUBTITLE_TRANSCRIPTION_CHUNK_FIRST_SECONDS', 15),
            'second_seconds' => (int) env('SUBTITLE_TRANSCRIPTION_CHUNK_SECOND_SECONDS', 20),
            'min_audio_seconds' => (int) env('SUBTITLE_TRANSCRIPTION_CHUNK_MIN_AUDIO_SECONDS', 45),
            'target_seconds' => (int) env('SUBTITLE_TRANSCRIPTION_CHUNK_TARGET_SECONDS', 20),
            'overlap_seconds' => (float) env('SUBTITLE_TRANSCRIPTION_CHUNK_OVERLAP_SECONDS', 2.0),
        ],
    ],

    'cohere' => [
        'url' => env('COHERE_ASR_URL', 'http://127.0.0.1:8787'),
        'token' => env('COHERE_ASR_TOKEN'),
        'model' => env('SUBTITLE_COHERE_MODEL', 'cohere-transcribe-2.0-nano'),
        'backend' => env('SUBTITLE_COHERE_BACKEND', 'auto'),
        'fallback_to_elevenlabs' => (bool) env('SUBTITLE_COHERE_FALLBACK_ELEVENLABS', true),
        'timeout_seconds' => (int) env('COHERE_ASR_TIMEOUT_SECONDS', 120),
        // Allow a small in-flight pipeline so decode overlaps with GPU inference
        // while the sidecar's internal semaphore serializes model execution.
        'max_inflight' => (int) env('SUBTITLE_COHERE_MAX_INFLIGHT', 4),
        'batch_size' => max(1, (int) env('COHERE_ASR_BATCH_SIZE', 8)),
        'chunking' => [
            'first_seconds' => (int) env('SUBTITLE_COHERE_FIRST_SECONDS', 6),
            'second_seconds' => (int) env('SUBTITLE_COHERE_SECOND_SECONDS', 15),
            'min_audio_seconds' => (int) env('SUBTITLE_COHERE_MIN_AUDIO_SECONDS', 12),
            'target_seconds' => (int) env('SUBTITLE_COHERE_TARGET_SECONDS', 25),
            'overlap_seconds' => (float) env('SUBTITLE_COHERE_OVERLAP_SECONDS', 1.5),
            'max_chunks' => (int) env('SUBTITLE_COHERE_MAX_CHUNKS', 0),
        ],
    ],

    'enrichment' => [
        'first_batch_seconds' => (int) env('SUBTITLE_ANALYSIS_FIRST_BATCH_SECONDS', 10),
        'first_batch_max_cues' => (int) env('SUBTITLE_ANALYSIS_FIRST_BATCH_MAX_CUES', 2),
        'batch_seconds' => (int) env('SUBTITLE_ANALYSIS_BATCH_SECONDS', 30),
        'balanced_batches' => (bool) env('SUBTITLE_BALANCED_BATCHES', true),
        'timeout_seconds' => (int) env('OPENAI_ENRICHMENT_TIMEOUT_SECONDS', 120),
        // Character-based batch sizing packs cues greedily up to this many
        // cumulative sourceText characters, capped at cue_batch_max_cues.
        // Small batches return sooner and let later cues run in parallel.
        'cue_batch_char_budget' => (int) env('SUBTITLE_ENRICHMENT_CUE_BATCH_CHAR_BUDGET', 250),
        'cue_batch_max_cues' => (int) env('SUBTITLE_ENRICHMENT_CUE_BATCH_MAX_CUES', 5),
    ],

    'providers' => [
        'codex_concurrency' => (int) env('SUBTITLE_CODEX_CONCURRENCY', 3),
        'claude_concurrency' => (int) env('SUBTITLE_CLAUDE_CONCURRENCY', 3),
        'local_llm_concurrency' => (int) env('SUBTITLE_LOCAL_LLM_CONCURRENCY', 2),
        'local_transcription_concurrency' => (int) env('SUBTITLE_LOCAL_TRANSCRIPTION_CONCURRENCY', 1),
        'concurrency_cache_store' => env('SUBTITLE_CONCURRENCY_CACHE_STORE', 'subtitle_concurrency'),
        'release_delay_seconds' => (int) env('SUBTITLE_CONCURRENCY_RELEASE_DELAY_SECONDS', 2),
        'lease_seconds' => (int) env('SUBTITLE_CONCURRENCY_LEASE_SECONDS', 660),
    ],

    'stalled_job' => [
        'enabled' => (bool) env('SUBTITLE_STALLED_JOB_WATCHER_ENABLED', true),
        // Buffer added to each stage timeout before a job is considered dead.
        // Comfortably above queue jitter and retry backoff.
        'slack_seconds' => (int) env('SUBTITLE_STALLED_JOB_SLACK_SECONDS', 120),
        // Per-stage ceilings. This watcher is a backstop for dead workers and
        // silently-lost batches, not a competitor to a job's own timeout, so
        // the ceilings deliberately sit above the work each stage performs.
        //   - `preparing` is pre-pickup queue wait; keep it generous so a brief
        //     worker backlog does not fail a job that is merely waiting.
        //   - `acquiring-audio`/`optimizing-audio`/`transcribing` each run as
        //     their own stage job with its own timeout (900/1200/up to 1260s), and the
        //     job stage is stamped when the next stage is dispatched, so each
        //     ceiling spans one stage's queue wait plus its work.
        //   - batch stages heartbeat updated_at on
        //     every progress step, so the ceiling only spans one stalled step.
        // Each ceiling plus slack must exceed retry_after of the connection
        // running that stage (redis 1380s for audio stages, redis-batch 360s
        // for analysis and finalization), so Redis redelivers a killed
        // worker's job before this watcher fails the run.
        'stage_timeout_seconds' => [
            'preparing' => (int) env('SUBTITLE_STALLED_PREPARING_TIMEOUT_SECONDS', 900),
            'acquiring-audio' => (int) env('SUBTITLE_STALLED_ACQUIRING_AUDIO_TIMEOUT_SECONDS', 1380),
            'optimizing-audio' => (int) env('SUBTITLE_STALLED_OPTIMIZING_AUDIO_TIMEOUT_SECONDS', 1380),
            'transcribing' => (int) env('SUBTITLE_STALLED_TRANSCRIBING_TIMEOUT_SECONDS', 1380),
            'tokenizing' => (int) env('SUBTITLE_STALLED_TOKENIZING_TIMEOUT_SECONDS', 600),
            'romanizing' => (int) env('SUBTITLE_STALLED_ROMANIZING_TIMEOUT_SECONDS', 600),
            'translating' => (int) env('SUBTITLE_STALLED_TRANSLATING_TIMEOUT_SECONDS', 600),
            'finalizing' => (int) env('SUBTITLE_STALLED_FINALIZING_TIMEOUT_SECONDS', 300),
        ],
        // Fallback for any stage not listed above.
        'default_stage_timeout_seconds' => (int) env('SUBTITLE_STALLED_DEFAULT_TIMEOUT_SECONDS', 600),
    ],
];
