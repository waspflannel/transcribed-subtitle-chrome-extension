# Transcribe Architecture

Created: 2026-04-28

## Purpose

Describe the system shape in a way future agents can inspect, validate, and modify safely.

## Current State


- Interface localization uses a shared nine-locale registry in `packages/localization`, independent of the transcription-language contract. Laravel loads website JSON catalogs through its native translator; web-only middleware selects the locale from validated query, encrypted cookie or browser preferences and restores the prior locale after the response. Localized URL variants preserve existing routes. The extension bundles its smaller catalogs and stores `interfaceLocale` in existing settings; panel and content contexts update together through the existing settings broadcast. Translation happens locally at rendering time and never modifies subtitle data or invokes a provider.

- Saved-generation deletion uses instance-scoped `DELETE /v1/subtitle-generations/{jobId}` and uses the locked deletion service, preserving cleanup. The extension revalidates its remembered generation on YouTube page entry; a missing generation falls back to another readable saved track or generation setup, without deletion polling. The existing job DELETE endpoint still cancels queued/running generation.

- First-subtitle experiment: chunked uploads use a 15-second opening and a 20-second second chunk plus the existing overlap; remaining chunks share the rest at a 20-second target with no chunk-count cap. Set second seconds to zero to skip the second opening chunk. Optimization registers all planned transcription jobs without extracting every slice first; each job extracts its own slice and uploads it immediately. The first analysis batch is capped at two cues and a 10-second span (one longer cue stays intact), retaining available neighboring context. Later analysis and correction batches use at most five cues and 250 source characters (one oversized cue stays intact). Full audio acquisition and WebM/Opus whole-file normalization still precede this handoff. All members remain in one transcription batch so early analysis cannot finalize an incomplete transcript.

- Cue segmentation for no-space scripts (Japanese, Chinese, Thai and similar): Scribe times these one character at a time, and held sung notes leave long gaps inside words. A pause between two such characters can break a cue only at an ICU (`intl`) word boundary; it forces a break before a kanji or katakana word and is otherwise a soft candidate for the 6-second/84-character limits. Sentence-final `。！？` always closes its cue; timing jitter and point timestamps cannot glue the next sentence onto it. Decisions read only the current cue and the incoming word, so published streaming cues never change.

- Draft cue generation excludes segments containing no Unicode letters or numbers before AI analysis, including cached transcripts. Remaining cues keep their text and timing and receive consecutive identities. Filtering never rewrites already published cues.

- The extension's generation selector chooses any configured BYOK API provider (`openai`, default; `anthropic`, `gemini`, `openrouter`, `cerebras`, `groq`, `deepseek`, `mistral`, `xai`, `openai_compatible`) or a connected subscription (`claude`, `codex`) per job, paired with the active transcription engine (`elevenlabs`, `whisper_compatible`, or `cohere_local`). Codex and Claude sessions share local login state, so they are capped (default 3) and a 401 inside a Codex turn clears the login only after a fresh session confirms it is gone. The backend persists the resolved provider/model and Fast preference on the job. Generation, later cards and Quick Fix use those saved values. Full lyrics replacement defaults to that selection and lets the user choose another provider/model/speed for the correction. The correction row pins its effective selection for alignment, parallel analysis, retries and stage tracing without changing the original job. Requests that omit correction selection and older rows inherit the original job. Provider switches need no worker restart. `AI_PROVIDER` supplies the default for generation API requests that omit the selector and for evaluations. Job reuse includes analysis provider, exact model, Fast preference, custom endpoint base URL, and transcription provider/model; transcript cache reuse remains independent of the analysis provider. Job history shows the saved generation provider, while correction status identifies the correction provider.

- Transcription ingestion mode is pinned on the job: `upload` is the default; opt-in `youtube_url` validates public/non-live video metadata and duration before Scribe fetches the canonical video URL. Both routes converge on the same chunk artifacts and merge/analysis continuation. Ingestion mode distinguishes job and transcript reuse. Vocabulary hints were removed; Scribe requests contain no keyterms. All OpenAI agents use low reasoning effort through the shared provider configuration.
- Processing versions live in `SubtitleProcessingVersion`: job analysis v20, transcript chunks v9 and learning-token cache v11. New work does not reuse earlier output that lost Korean spaces, moved zero-duration suffixes into the next cue, or split Japanese words at sung pauses; retained tracks remain readable until expiry. Requested translations and readings must be usable strings. Invalid output fails visibly after at most one identical analysis retry while the run remains active.

- Application code lives in `app/backend` and `app/extension`.
- Repository knowledge lives in `docs/`.
- Agent harness scripts live in `scripts/agent/`.
- Local runtime scripts live in `scripts/runtime/`; production and release scripts live in `scripts/ops/`, with the production runbook in `docs/operations/production-hosting-and-ops.md`.
- Execution plans live in `docs/exec-plans/`.
- Canonical API/data contracts live in `packages/contracts`.
- The canonical language catalog lives in `packages/contracts/languages.json`; `auto` is source-only. Internal WER-ranked transcription tags remain on catalog entries for ops, but the website and extension language pickers list supported languages without quality tiers.
- The backend exposes `GET /up`, `GET|PUT /v1/settings`, subtitle generation/history/status/deletion, lyrics correction/cancellation, Quick Fix and learning-token APIs under `/v1`. All API requests carry a validated extension installation ID.
- The extension detects YouTube watch URLs and YouTube Shorts URLs, normalizes both to the canonical 11-character YouTube video ID, and reuses the same subtitle job pipeline and generated-track cache.
- The Laravel web app exposes the localized How To Use guide at `/` and the private-instance Models & API configuration page at `/settings`. `/settings` configures encrypted backend provider keys/models, Claude/Codex subscriptions, default transcription engine, and optional track retention through `GET|PUT /v1/settings`, `/v1/claude*`, and `/v1/codex*`, while the extension Settings tab links directly to `/settings` alongside browser-local extension settings. No API returns stored keys. Environment configuration remains available; workers refresh provider settings before every job.
- This is a personal local/self-hosted BYOK application. The installation owns jobs, tracks and corrections. There are no application accounts, subscriptions, billing ledger operations or paid tiers. Legacy account and billing tables are removed by migration.
- HTTP access is restricted to loopback or explicitly configured trusted networks, expected hosts and same-origin/extension requests; `INSTANCE_ALLOWED_EXTENSION_IDS` optionally pins the extension IDs. External tools (yt-dlp, its JS runtime, ffmpeg) receive an allowlisted environment from `App\Support\ChildProcessEnvironment`. The install ID remains a device signal, not ownership or authentication. The backend is not a public multi-user service.
- Subtitle jobs, per-run trace events, generated tracks, Laravel batch metadata, failed jobs, cache rows, and short-lived job artifacts persist in Postgres. SQLite is test-only through PHPUnit's isolated in-memory profile.
- Current subtitle generation runs through Redis queues on work-type queues (with single-worker hot-path streaming for eligible Speed 1 runs). Generation work (acquire, optimize, transcription chunks) uses the `redis` connection (retry 1380s, worker timeout 1320s); batch work (analysis, merge, prepare/publish, refinement, lyrics correction) uses `redis-batch` (retry 360s, worker timeout 330s) so crashed work is redelivered before the stalled-job check. A redelivered acquisition re-claims its run under a per-run lock; a redelivered merge re-dispatches pending analysis; Prepare assembles and publishes the track in one locked transaction (no separate finalize job). The transcript cache is upserted after the merge commit and is best-effort. A transcript with only symbols fails as `no_speech`. Trace events older than 30 days are pruned daily. Generation orchestration uses `subtitle-generation` queues, AI cue/token/translation/romanization batches use `subtitle-batch` queues, and local workers are started explicitly by the runtime launcher or `php artisan subtitles:dev-workers`. `AcquireSubtitleAudio` downloads YouTube audio into a per-run workspace directory (or short-circuits on the per-video transcript cache). `OptimizeSubtitleAudio` normalizes WebM/Opus or short audio and plans overlapping chunks; chunked M4A goes directly to per-slice preparation (with M4A stream-copy disabled by default and opt-in via `SUBTITLE_AUDIO_STREAM_COPY_M4A_CHUNKS=true`). A generation-family batch of `TranscribeSubtitleAudioChunk` jobs independently extracts 16 kHz mono FLAC slices and uploads them (or reads loopback audio files directly on `cohere_local`) to the active transcription adapter (`elevenlabs`, `whisper_compatible`, or `cohere_local`) for word timestamps (short audio rides the same path as one prepared whole-file chunk). Stable completed prefixes dispatch analysis while other members continue, keeping chronological slice order so chunk 0 is not starved. `MergeSubtitleTranscript` reconciles unique, temporally overlapping boundary words before applying midpoint ownership (automatic language uses confidence-weighted owned speech across chunks), stores the final transcript/draft cues, and reconciles missing analysis work. The per-run audio workspace is reclaimed by merge, failure, and job resets. Transcripts are cached per video, requested language, transcription provider, endpoint origin, and transcription model, so repeat generation can skip acquisition/preparation/transcription and start at analysis dispatch.
- Each created or reset subtitle generation has a `run_id` that is carried by queued work. Workers skip stale queued payloads before provider calls or artifact writes when the queued run no longer matches the current job row, and the skip is recorded in sanitized trace events.
- Default generation is transcript-first: Scribe words become fixed timed cues and WebVTT, then one Laravel AI analysis call per batch returns learner tokens, requested translations, and requested readings. The backend validates cue identity, sequential token indexes, lexical text and required strings. The prompt preserves spoken wording, spelling, dialect and grammar while choosing token boundaries. If tokens do not spell the cue text in order (ignoring case, spacing and punctuation), the batch gets its one retry; the retry's wording is then accepted. Shared neighboring cues appear once in `contextCues`; timestamps are never delegated to the model. Completed batches use one `ANALYZED_CUES` artifact. There are no tokenization-only agents, script-based token fallbacks, split repairs, or separate romanization jobs.
- Romanization is controlled by `includeRomanization` and returned by the same analysis call for non-Latin tracks (or `LocalCueRomanizer` on Speed 1). Word cards are generated only on demand after completion. The job status response includes a growing partial track. A short opening audio chunk publishes closed cues before the unresolved overlap; analysis starts while later chunks transcribe. Cue IDs, timings and analysis batch bounds stay fixed as cues append. Completed annotations overlay in any order; `readyThroughMs` advances only through contiguous analyzed cues. Passive partial responses expose timed cue text/annotations without interactive word-card enrichment, while Speed 1 fast-tier partial/completed cues may carry local tokenized `tokens` alongside optional `quality_tier`. Per-batch overlap locks and artifact checks prevent duplicate analysis; finalization requires every persisted batch index.
- Same-language source/target requests keep transcript subtitles, set translated text to the source text, and skip cue translation/card enrichment while keeping tokenizer output and optional romanization where applicable.
- On-click word cards call the backend one token at a time, use the saved job provider/model with the effective source and selected target language, cache by token/context/language/model, and patch the stored track for reuse.
- Completed tracks expose the narrow lyrics editing exception: full replacement validates obvious junk before queueing, aligns once, checks ordered known cue references and complete in-range pasted-part consumption, then runs independent analysis batches concurrently on the shared analysis worker pool. It publishes on the last successful batch through revisioned encrypted correction state with public stages, cancellation, and atomic publication. Song-match/completeness and derived-output quality gates remain removed; missing analysis details are tolerated and partial merging is unavailable. Generation retains strict analysis validation; Quick fix changes one source token and refreshes its cue translation, enabled romanization, and word cards in one backend AI request before publishing fresh track/cue identities. It checks only the edited cue before the paid call and fails with 422 `token_span_not_found`, leaving the track unchanged, when the stored tokens cannot locate the word. Lyrics replacement drops aligned chunks without letters or numbers, splits pasted no-space scripts at ICU word boundaries (NFC text), aligns with compact `{cueId, endPartIndex}` output, and gives a cue with no usable tokens one whole-line token.

## Selected Stack

```text
Extension
  - WXT 0.20.x
  - TypeScript 5.9.x

Backend
  - Laravel 13.x
  - Laravel scheduler
  - Laravel Redis queues and database-backed job batches
  - Laravel migrations and Eloquent
  - Postgres + Redis runtime profile
  - SQLite for PHPUnit in-memory tests only
  - Laravel AI SDK (plus hardened custom gateway) for structured BYOK and CLI text-analysis agents
  - Laravel HTTP client for ElevenLabs Scribe, Whisper-compatible, and local Cohere Transcribe 2 adapters
  - Laravel HTTP client for optional ElevenLabs Audio Isolation
  - Configurable `ffmpeg` binary for Scribe audio preparation
  - Configurable `yt-dlp` binary for the first YouTube audio acquisition proof
  - Laravel Boost 2.x as development tooling
  - Local Boost skills routed by `docs/references/boost-skill-routing.md`

Contracts
  - OpenAPI / JSON Schema canonical files
  - TypeScript extension types generated or checked from schemas
  - Laravel request/response validation checked against schemas
```

## Product Runtime Shape

```text
Chrome extension (Watch / History / Settings)
  -> private Laravel /v1 API (installation ID, no account)
  -> Postgres jobs, saved tracks and encrypted instance settings
  -> Redis subtitle-generation workers (default 32)
      YouTube audio / browser captions -> FFmpeg -> ElevenLabs / Whisper-compatible / Cohere Transcribe 2
  -> Redis subtitle-batch workers (default 64)
      saved analysis provider/model -> Speed 1 fast track, optional Speed 2 refinement, tokens, translation and readings
  <- partial subtitles, then completed synchronized track
  -> on-demand cards and Quick Fix with saved generation provider/model
  -> lyrics replacement with its own saved provider/model/speed
```

All jobs share one performance class. Machine/provider concurrency, timeouts and retry bounds remain configurable technical controls. A nonblocking warning appears above 30 minutes; there is no product duration cap. Tracks are kept indefinitely by default. Setting retention days recalculates existing track deadlines from generation time; disabling retention clears them. Temporary audio and correction state are always cleaned up.

## Boundary Model

Use this directional model unless a later decision record changes it:

```text
Contracts -> Config -> Persistence -> Services -> HTTP/UI
```

Rules:

- Dependencies should move in one direction through the layers.
- Cross-cutting concerns should enter through explicit provider services.
- Boundary inputs should be parsed or validated before internal use.
- Runtime side effects should be isolated from pure domain logic.
- Generated or external schemas should be documented under `docs/generated/`.
- Extension code must not call AI providers directly.
- Provider keys pass from the Settings form to the private backend and are encrypted there. The extension clears key inputs and never persists or reads back secrets.
- External provider responses must be normalized before storage or extension exposure.
- Use Laravel AI SDK provider identity and primitives where they fit; keep narrow provider requests only for capabilities the SDK wrapper does not expose.
- Eloquent models are internal details, not API contracts.

## Mechanical Enforcement Targets

Current local enforcement:

- `packages/contracts`: `npm run check`
- `app/backend`: `php artisan test --compact`
- `app/extension`: `npm test`, `npm run compile`, and `npm run build`
- repository harness: `.\scripts\agent\check.ps1`
- local generation metrics: `php artisan subtitles:metrics --json`
- production readiness: `php artisan ops:production-check --target=production --json`
- managed Laravel deploy helper: `.\scripts\ops\deploy-managed-laravel.ps1`
- first Ubuntu/EC2 host boot: `./scripts/ops/deploy-ubuntu.sh`

Promote these into CI when a remote repository workflow is introduced.

Future enforcement targets:

- Disallow cross-layer imports.
- Require validation at external input boundaries.
- Require structured logging in runtime code.
- Limit file size in shared and runtime directories.
- Require tests for shared helpers and business rules.
- Require remediation-oriented messages for custom lints.

## Decision Log

Record architecture decisions in `docs/design-docs/index.md` or a dedicated decision file when they affect future work.

Progressive upload runs report a provisional language for the available speech prefix. Final merge chooses the dominant language from confidence-weighted owned speech across all chunks. AI requests retain the requested source language: automatic mode identifies each cue and token from its text, so an English intro cannot disable translation of later Punjabi cues. Only an explicitly selected source language matching the target skips translation. Final merge reconciles all missing analysis dispatches and waits for every result before persisting a track. Word-card details are generated only when a user clicks a token, then cached and persisted into that track. Silent chunks are allowed; an entirely silent transcript still fails visibly. The URL ingestion option remains a single whole-video request.

- Optimization is serialized per run. It accepts only the optimization stage, saves a transcription continuation before publishing, and recovers missing publication without preparing audio again. Advanced-stage redelivery leaves analysis untouched. Duplicate recovered chunks use existing locks/artifacts.
- Cloud API provider calls have no local concurrency or per-minute admission limits; custom local LLM and transcription endpoints retain separate local concurrency caps (`SUBTITLE_LOCAL_LLM_CONCURRENCY=2`, `SUBTITLE_LOCAL_TRANSCRIPTION_CONCURRENCY=1`). Codex and Claude retain separate caps of three concurrent CLI sessions because they share local login files. Subtitle API routes (`POST /v1/subtitle-jobs`, `GET /v1/subtitle-jobs/{jobId}`, `GET /v1/subtitle-jobs/{jobId}/events`, `POST /v1/prefetch`) have no throughput throttles; Codex and Claude login routes remain throttled. Identical card misses serialize and recheck the cache; conflicting track edits reject before paid work. Requests rejected by local admission release queued work without consuming provider exception retries.

## Review fixes (2026-11-08)

Job polling uses a one-second interval with cross-tab pacing and a 30-second timeout. Contract errors stop immediately; transient failures retry at five seconds, at most six consecutive times. sinceRevision omits unchanged partial tracks. The background pushes state through panel ports, with a 30-second fallback poll. Rendering preserves the saved source language. Overlapping cues select the latest start. Ads hide the overlay until playback resumes.

Reasoning defaults to low. Codex and Claude concurrency defaults to 3. Direct full download defaults on. Existing environment overrides remain effective. Stage starts refresh the active run heartbeat even without progress changes. Claude prompts hold shared runtime locks; disconnect and account replacement require exclusive ownership.

## Status streams and generated validation

GET `/v1/subtitle-jobs/{jobId}/events` accepts the same installation header as polling. Each `update` SSE event contains the existing JobResponse JSON. Streams last at most 20 seconds and close on terminal status. Disable proxy buffering. The extension reconnects and falls back to polling on transport failure. Contract errors remain terminal. Persisted operations recover after worker suspension; streams are never the durable job owner.

Partial tracks are assembled from draft and analysis artifacts on read. Reads do not lock the job or store a preview. Revision, contiguous readyThroughMs and sinceRevision behavior stay the same.

Contracts build generates standalone validators beside the types. The extension runs these without eval or runtime Ajv imports. Schema changes must rebuild both artifacts. No new environment settings are required.

## Review simplification

The extension background has separate generation, panel, corrections and state modules. The fixed backend instance ID no longer partitions local tracks or operations. Install-session and operation ownership checks still protect asynchronous work.

Provider cost estimates and their database column are removed. Metrics report timing, queue waits and first-cue availability. Stage events and errors remain; redundant queue lifecycle trace rows are removed. Trace inserts use a nested transaction/savepoint so a best-effort failure cannot abort an outer Postgres transaction.

The migration drops inert users, billing_usage_events, stripe_webhook_events, personal_access_tokens and password_reset_tokens. No application code references these tables. Back up before migration: restoring these records requires a database backup. Metadata prefetch and its default-off flag are removed. Acquisition fetches fresh metadata. Legacy queued job reads remain for upgrade recovery; correction queued status is live.

## Saved-output accuracy evaluation

`php artisan subtitles:eval` scores saved tracks or cached transcripts against a JSON gold set. WER/CER and token-boundary scores run offline. Optional translation judging requires `--judge`. No API contract or environment setting changes. See `docs/evals/subtitle-accuracy.md`.

## Creator captions and transcript context

`SUBTITLE_CREATOR_CAPTIONS=true` prefers manually uploaded source-language captions. New jobs pin this preference and record `transcript_source` as `scribe` or `creator_captions`. Job processing version v21 and transcript cache v10 invalidate output from the previous chunk plan. New jobs default to Scribe-only generation (`SUBTITLE_CREATOR_CAPTIONS=false`), skipping caption metadata/download processes and alignment while keeping progressive drafts enabled, including transcript cache hits. Setting `SUBTITLE_CREATOR_CAPTIONS=true` opts in; caption selection is applied again for each new generation. Learning-card cache v11 also stays unchanged.

The backend fetches only manual subtitles using yt-dlp `--write-subs --no-write-auto-subs`. Caption text is parsed from VTT and aligned through the existing lyrics alignment agent onto Scribe-derived timing slots. The alignment uses the saved generation model and consumes an additional provider call when manual captions exist. Download, language mismatch, oversized files/text and alignment failures fall back to Scribe. Temporary caption files are deleted. Raw caption text and prompts are not logged.

Manual-caption jobs wait for full-transcript alignment before publishing drafts so an early cue cannot later change identity or text. Without matching manual captions, progressive drafts remain enabled. If automatic source selection has no metadata language, manual-caption selection waits for Scribe's detected language. Missing/failed caption retrieval is pinned for that run. Successful and fallback final tracks remain distinguishable on the job. Disable the flag to use Scribe-only generation; restart workers after config changes.

`SUBTITLE_FULL_TRANSCRIPT_CONTEXT=true` prepends full merged transcript text to analysis input. `SUBTITLE_FULL_TRANSCRIPT_MAX_CHARACTERS=60000` bounds that stable leading section by Unicode characters; zero disables it. Batches started before merge keep their existing nearby-cue context. Full text is untrusted prompt data. Caption-derived jobs use caption text for this section. Stable leading text allows provider prompt caching where supported. No new wire fields or API endpoints are added.

After deployment run migrations, clear/rebuild Laravel config and restart workers. Back up before the preceding deletion migration. Use `subtitles:eval` on saved generations to compare these settings; no paid comparisons were run during implementation.

## Near-Instant Pipeline & Local Cohere Transcribe 2 (2026-12-07)

- **Event-driven SSE delivery (`SubtitleJobEventBus`)**: `GET /v1/subtitle-jobs/{jobId}/events` subscribes to Redis Pub/Sub channel `subtitle-job-events:{jobId}` (with a 1-second timeout fallback), pushing job/partial/track updates immediately instead of database polling. The extension removes the artificial pre-stream delay and parallelizes settings + tab snapshot loading, appending incremental cues via `TextTrack.addCue(new VTTCue(...))` (`WebVttTrackBinding.appendCues`).
- **Local Cohere Transcribe 2 sidecar (`app/asr-cohere/`) & pluggable ASR**: A persistent FastAPI sidecar runs `CohereLabs/cohere-transcribe-2.0` / `cohere-transcribe-2.0-nano` (`POST /v1/transcribe`, `/v1/transcribe-batch`, `/v1/transcribe/upload`, `/v1/nlp/prepare`, `GET /health`), routed via `TranscriptionProviderResolver` (`elevenlabs`, `whisper_compatible`, or `cohere_local`). The sidecar decodes each local audio file once to 16 kHz mono float32 PCM (PyAV when installed, else single FFmpeg `f32le` pipe) into a thread-safe, memory- and TTL-bounded LRU cache (`DecodedAudioCache`, configurable via `COHERE_ASR_DECODE_CACHE_MAX_ENTRIES`, `COHERE_ASR_DECODE_CACHE_MAX_MB`, `COHERE_ASR_DECODE_CACHE_TTL_SECONDS`) and extracts slices in RAM outside the GPU semaphore. `TransformersCohereBackend` executes `/v1/transcribe-batch` slices in true GPU-batched forward passes (`COHERE_ASR_BATCH_SIZE`, default 8) with recursive OOM split fallback and opt-in `COHERE_ASR_TORCH_COMPILE` (default `false`). On `cohere_local` direct-slice runs, opening chunk 0 runs solo first for minimal first-cue latency, while remaining chunks `1..N` run in GPU batches via `CohereLocalTranscriptionService::transcribeBatch()` (`TranscribeSubtitleAudioChunkBatch` in `SubtitleGenerationPipeline`), preserving uncapped `<= 28s` slicing via `ScribeAudioChunker`, opt-in M4A stream-copy chunk extraction (`SUBTITLE_AUDIO_STREAM_COPY_M4A_CHUNKS`), progressive prefix analysis, and automatic fallback to ElevenLabs when configured. `POST /v1/prefetch` and `AudioPrefetchService` speculatively warm canonical YouTube watch metadata (async on the generation queue when non-sync, debounced by 1.5s per tab in the extension). Strictly when `cohere_local` is the active healthy provider, the language is supported by Cohere, and no `SubtitleJob` is currently running (`$0` API cost), prefetch also downloads local audio under `SUBTITLE_AUDIO_TEMP_DIR/prefetch/<videoId>` (bounded LRU via `SUBTITLE_PREFETCH_MAX_AUDIO_FILES=3`, TTL `SUBTITLE_PREFETCH_TTL_SECONDS=600`, toggleable via `SUBTITLE_PREFETCH_LOCAL_AUDIO` and `SUBTITLE_PREFETCH_LOCAL_CHUNK0`) and pre-transcribes chunk 0 (`sourceLanguage: 'auto'`); `SubtitleGenerationPipeline` copies the prefetched file into the run workspace, seeds chunk 0 and publishes its prefix immediately when provider/model/bounds/auto-language match, and dispatches only remaining chunks `1..N` (or `MergeSubtitleTranscript` directly for single-chunk clips), falling back cleanly on missing/evicted files and remaining strictly metadata-only for `elevenlabs`/`whisper_compatible`; `ScribeAudioChunker::orderChunksForPlayhead()` keeps slice 0 first when ordering around `playheadSeconds`; `YouTubeCreatorCaptions::parseTimedCues()` ingests validated non-ASR browser VTT captions directly (`transcript_source = 'browser_captions'`) via `youtube-player-bridge.content.ts`.
- **Two-Speed Enrichment & Hot-Path Streaming (`SubtitleRefinementPipeline`, `StreamingHotPathOrchestrator`)**: Speed 1 (Initial analysis) produces immediate ready tracks (`quality_tier = 'fast'`) using `LocalCueTokenizer` (Unicode + sidecar/ICU/grapheme fallback matching `LearningTokenOutputValidator`), `LocalCueRomanizer`, and `StreamingCompactTranslationService` (`CompactTranslationAgent` via `FastTranslationModelSelector`, or opt-in loopback `LocalFastTranslationService` when `SUBTITLE_LOCAL_FAST_TRANSLATION=true` and its `/health` probe is ready, using the `local_fast_translator` `ProviderAdmission` slot with circuit-breaker fallback to cloud `CompactTranslationAgent`). `GET /v1/settings` exposes `localFastTranslator` health (`enabled`, `available`, `configured`, `model`, `url`), and `POST /v1/subtitle-jobs` accepts optional per-job `initialAiProvider`/`initialAiModel`/`initialAiFastMode` (including `local_fast_translator` or any configured provider) and `refinementEnabled` so Initial analysis and Refinement can be pinned independently (an explicit cloud `initialAiProvider` bypasses the local translator; `refinementEnabled: false` skips Speed 2). When enabled, `RefineSubtitleTrackJob` runs Speed 2 (Refinement) asynchronously with the job's saved provider/model and immutable `cueId`/`startMs`/`endMs`/`sourceText`, cancelling automatically on user quick-fix, lyrics correction, or cancellation. `cohere_local` audio runs and multi-batch cached/browser-caption runs use the shared parallel chunk/analysis pipeline so chunk-0 prefix publishing and parallel `subtitle-batch` translation stay active (`SUBTITLE_COHERE_MAX_INFLIGHT=4` lets CPU slice decoding overlap with serialized sidecar GPU inference). Single-batch `browser_captions` and cached transcripts use `StreamingHotPathOrchestrator` inline without intermediate queue hops. All new capabilities are toggleable via `config/subtitles.php` flags (`SUBTITLE_SSE_REDIS_PUBSUB`, `SUBTITLE_PREFETCH_ENABLED`, `SUBTITLE_CAPTION_FAST_PATH`, `SUBTITLE_TWO_SPEED_ENABLED`, `SUBTITLE_LOCAL_FAST_TRANSLATION`, `SUBTITLE_HOT_PATH_STREAMING`).
- **Client IndexedDB LRU Track Cache (`app/extension/utils/track-cache.ts`)**: `active-tracks.ts` backs up its 5-entry `chrome.storage.local` mirror with a 200-entry IndexedDB LRU store (`transcribed-subtitles-track-cache`) respecting track expiration and degrading to a no-op when IndexedDB is unavailable.
- **Multi-threaded FrankenPHP HTTP Server (`app/backend/docker/frankenphp/`, `compose.yaml`, `scripts/desktop/`, `scripts/runtime/`)**: Both the local Docker `backend` service and the packaged desktop container run Laravel on `dunglas/frankenphp:php8.4-bookworm` in classic mode (fresh PHP state per request, zero singleton-state risk) instead of `php artisan serve`, excluding `/v1/subtitle-jobs/*/events` from response compression with `enable_full_duplex` and `output_buffering = Off` so SSE streams flush immediately. Local runtime launchers (`start-local-backend-workers.ps1`, `quick-start.ps1`, `start-local-dev.ps1`) start the Docker FrankenPHP `backend` by default when Docker is active while keeping native host `queue:work` workers and `cohere-asr` on the host, with `-UsePhpServe` or `-SkipDocker` fallback to `php artisan serve`.
- **On-Demand Local Model Load/Unload Lifecycle (`POST /v1/local-models/sync`)**: Both local sidecars — Cohere ASR (`app/asr-cohere/`, `:8787`) and the local fast translator (`jinference.exe`, `:8788`) — boot in zero-VRAM standby (`GET /health` returns `ok: true, loaded: false`, plus `gpu_layers`/`cpu_layers` on `jinference`), expose explicit `POST /v1/load` and `POST /v1/unload` lifecycle controls, lazy-load weights on the first inference request, and auto-unload back to standby after an idle timeout. `GET /v1/settings` surfaces `cohereLocal.loaded` and `localFastTranslator.{loaded, gpuLayers, cpuLayers}` while keeping standby models `configured: true` so generation can start directly. When the extension switches Watch `initialAiProvider`, `transcriptionProvider`, or `cohereModel`, its background calls `POST /v1/local-models/sync` non-blockingly so the backend unloads deselected local models immediately, re-places Qwen onto freed GPU VRAM when Cohere unloads while Qwen had CPU-offloaded layers, and returns refreshed `InstanceSettings` to update extension badges over the panel port.
