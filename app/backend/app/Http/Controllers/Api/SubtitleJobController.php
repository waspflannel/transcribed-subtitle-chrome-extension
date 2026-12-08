<?php

namespace App\Http\Controllers\Api;

use App\Ai\SubtitleModel;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelSubtitleLyricsRequest;
use App\Http\Requests\CorrectSubtitleLyricsRequest;
use App\Http\Requests\CreateSubtitleJobRequest;
use App\Http\Requests\ListSubtitleJobsRequest;
use App\Http\Requests\PrefetchAudioRequest;
use App\Http\Requests\QuickFixSubtitleTokenRequest;
use App\Http\Resources\SubtitleJobHistoryResource;
use App\Http\Resources\SubtitleJobResource;
use App\Http\Resources\SubtitleTrackLyricsCorrectionResource;
use App\Http\Resources\SubtitleTrackResource;
use App\Jobs\PrefetchSubtitleAudioJob;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrackLyricsCorrection;
use App\Services\Audio\AudioPrefetchService;
use App\Services\InstanceSettings;
use App\Services\Subtitles\LyricsCorrectionService;
use App\Services\Subtitles\SubtitleJobEventBus;
use App\Services\Subtitles\SubtitleJobService;
use App\Services\Subtitles\SubtitleQueue;
use App\Services\Transcription\VideoTranscriptCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubtitleJobController extends Controller
{
    public function index(ListSubtitleJobsRequest $request): JsonResponse
    {
        $now = now();
        $terminalCutoff = now()->subDays(30);
        $videoId = $request->validated('youtubeVideoId');
        $query = SubtitleJob::query()
            ->with('track:id,subtitle_job_id,public_id,generated_at,expires_at');

        if ($videoId !== null) {
            $query->where('youtube_video_id', $videoId)
                ->where('status', 'completed')
                ->whereIn('processing_version', SubtitleJobService::currentProcessingVersions())
                ->whereHas('track', fn ($query) => $query->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now)));
        } else {
            $query
                ->where(function ($query) use ($now, $terminalCutoff): void {
                    $query
                        ->where(function ($query): void {
                            $query
                                ->whereIn('status', ['queued', 'running']);
                        })
                        ->orWhere(function ($query) use ($now): void {
                            $query
                                ->where('status', 'completed')
                                ->whereHas('track', fn ($query) => $query->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now)));
                        })
                        ->orWhere(function ($query) use ($terminalCutoff): void {
                            $query
                                ->whereIn('status', ['failed', 'cancelled'])
                                ->where('updated_at', '>=', $terminalCutoff);
                        });
                })
                ->orderByRaw("case when status in ('queued', 'running') then 0 else 1 end")
                ->limit(25);
        }

        $jobs = $query->latest('updated_at')->latest('id')
            ->get()
            ->map(fn (SubtitleJob $job): array => SubtitleJobHistoryResource::make($job)->resolve())
            ->values();

        return response()->json(['jobs' => $jobs]);
    }

    public function store(CreateSubtitleJobRequest $request, SubtitleJobService $subtitleJobs): JsonResponse
    {
        $job = $subtitleJobs->generate(
            payload: $request->subtitlePayload(),
            installId: $request->extensionInstallId(),
        );

        return response()->json(
            SubtitleJobResource::make($job)->resolve(),
            $job->hasReadyTrack() ? 200 : 202,
        );
    }

    public function show(Request $request, string $jobId): JsonResponse
    {
        $request->validate(['sinceRevision' => ['sometimes', 'integer', 'min:0']]);
        $job = SubtitleJob::query()
            ->with('track')
            ->where('public_id', $jobId)
            ->where(function ($query): void {
                $query
                    ->whereIn('processing_version', SubtitleJobService::currentProcessingVersions())
                    ->orWhereIn('status', ['queued', 'running', 'failed', 'cancelled']);
            })
            ->first();

        if ($job === null || ($job->status === 'completed' && ! $job->hasReadyTrack())) {
            abort(404);
        }

        return response()->json(SubtitleJobResource::make($job)->resolve());
    }

    public function events(Request $request, string $jobId, SubtitleJobEventBus $eventBus): StreamedResponse
    {
        // Validate before sending headers so missing jobs retain their normal HTTP error.
        $this->show($request, $jobId);

        return response()->eventStream(function () use ($request, $jobId, $eventBus): \Generator {
            yield from $eventBus->streamUpdates(
                $jobId,
                fn (): array => $this->show($request, $jobId)->getData(true),
            );
        });
    }

    public function destroyGeneration(Request $request, string $jobId, SubtitleJobService $subtitleJobs): JsonResponse
    {
        $job = SubtitleJob::query()
            ->where('public_id', $jobId)
            ->whereIn('status', SubtitleJobService::TERMINAL_STATUSES)
            ->firstOrFail();

        abort_unless($subtitleJobs->delete($job, terminalOnly: true), 404);

        return response()->json(['ok' => true]);
    }

    public function cancel(
        Request $request,
        string $jobId,
        SubtitleJobService $subtitleJobs,
    ): JsonResponse {
        $job = SubtitleJob::query()
            ->with('track')
            ->where('public_id', $jobId)
            ->firstOrFail();

        $cancelled = $subtitleJobs->cancel($job);

        return response()->json(SubtitleJobResource::make($cancelled)->resolve());
    }

    public function correctLyrics(
        CorrectSubtitleLyricsRequest $request,
        string $jobId,
        LyricsCorrectionService $corrections,
    ): JsonResponse {
        $job = $this->findJob($jobId);

        $correction = $corrections->submit(
            job: $job,
            lyrics: $request->lyrics(),
            expectedTrackId: (string) $request->validated('expectedTrackId'),
            selection: $request->validated('aiProvider') !== null
                ? SubtitleModel::configured($request->validated('aiProvider'), $request->validated('aiModel'), $request->boolean('aiFastMode'))
                : null,
        );

        return response()->json(SubtitleTrackLyricsCorrectionResource::make($correction)->resolve(), 202);
    }

    public function lyricsCorrectionStatus(Request $request, string $jobId): JsonResponse
    {
        $correction = SubtitleTrackLyricsCorrection::query()
            ->with('track.job')
            ->whereHas('track', fn ($query) => $query->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->whereHas('track.job', fn ($query) => $query->where('public_id', $jobId))
            ->firstOrFail();

        return response()->json(SubtitleTrackLyricsCorrectionResource::make($correction)->resolve());
    }

    public function cancelLyrics(
        CancelSubtitleLyricsRequest $request,
        string $jobId,
        LyricsCorrectionService $corrections,
    ): JsonResponse {
        $job = $this->findJob($jobId);
        $correction = $corrections->cancel($job, (string) $request->validated('attemptId'));

        return response()->json(SubtitleTrackLyricsCorrectionResource::make($correction)->resolve());
    }

    public function quickFixToken(
        QuickFixSubtitleTokenRequest $request,
        string $jobId,
        string $cueId,
        int $tokenIndex,
        LyricsCorrectionService $corrections,
    ): JsonResponse {
        $job = $this->findJob($jobId);
        $track = $corrections->quickFix(
            job: $job,
            cueId: $cueId,
            tokenIndex: $tokenIndex,
            payload: $request->validated(),
        );

        return response()->json(SubtitleTrackResource::make($track)->resolve());
    }

    public function prefetch(PrefetchAudioRequest $request, AudioPrefetchService $prefetch): JsonResponse
    {
        $videoId = (string) $request->validated('youtubeVideoId');
        $canonicalUrl = 'https://www.youtube.com/watch?v='.$videoId;

        if (! $prefetch->isEnabled()) {
            return response()->json([
                'youtubeVideoId' => $videoId,
                'cached' => false,
                'available' => false,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ]);
        }

        $existing = $prefetch->get($videoId);
        if ($existing !== null && ! $prefetch->needsLocalAudioUpgrade($videoId)) {
            $duration = $existing['durationSeconds'] ?? null;
            $status = $prefetch->status($videoId);

            return response()->json([
                'youtubeVideoId' => $videoId,
                'cached' => true,
                'available' => true,
                ...(is_int($duration) ? ['durationSeconds' => $duration] : []),
                'status' => $status['status'],
                'audioReady' => $status['audioReady'],
                'chunk0Ready' => $status['chunk0Ready'],
            ]);
        }

        if (config('queue.default') === 'sync' || SubtitleQueue::connection() === 'sync') {
            return response()->json($prefetch->prefetch($videoId, $canonicalUrl));
        }

        $prefetch->markQueuedIfLocalEligible($videoId);
        PrefetchSubtitleAudioJob::dispatch($videoId, $canonicalUrl);
        $status = $prefetch->status($videoId);

        return response()->json([
            'youtubeVideoId' => $videoId,
            'cached' => false,
            'available' => false,
            'queued' => true,
            'status' => $status['status'],
            'audioReady' => $status['audioReady'],
            'chunk0Ready' => $status['chunk0Ready'],
        ]);
    }

    public function prefetchStatus(string $youtubeVideoId, AudioPrefetchService $prefetch): JsonResponse
    {
        return response()->json($prefetch->status($youtubeVideoId));
    }

    public function audioCacheStatus(
        Request $request,
        string $youtubeVideoId,
        VideoTranscriptCache $transcriptCache,
        InstanceSettings $instanceSettings,
    ): JsonResponse {
        $instanceSettings->apply();
        $provider = $instanceSettings->transcriptionProvider();
        $ingestionMode = (string) config('subtitles.transcription.ingestion_mode', 'upload');
        $rawLanguage = trim((string) $request->query('sourceLanguage', ''));
        $sourceLanguage = preg_match('/^[a-z]{2,8}$/', $rawLanguage) === 1 ? $rawLanguage : null;

        $status = $transcriptCache->statusForVideo(
            youtubeVideoId: $youtubeVideoId,
            ingestionMode: $ingestionMode,
            transcriptionProvider: $provider,
            requestedSourceLanguage: $sourceLanguage,
        );

        return response()->json([
            'youtubeVideoId' => $youtubeVideoId,
            'cached' => $status['cached'],
            'cachedCount' => $status['cachedCount'],
        ]);
    }

    public function clearAudioCache(
        string $youtubeVideoId,
        VideoTranscriptCache $transcriptCache,
        AudioPrefetchService $prefetch,
    ): JsonResponse {
        $clearedCount = $transcriptCache->forgetForVideo($youtubeVideoId);
        $prefetch->forget($youtubeVideoId);

        return response()->json([
            'youtubeVideoId' => $youtubeVideoId,
            'cached' => false,
            'cachedCount' => 0,
            'clearedCount' => $clearedCount,
        ]);
    }

    private function findJob(string $jobId): SubtitleJob
    {
        return SubtitleJob::query()
            ->with('track')
            ->where('public_id', $jobId)
            ->whereIn('processing_version', SubtitleJobService::currentProcessingVersions())
            ->firstOrFail();
    }
}
