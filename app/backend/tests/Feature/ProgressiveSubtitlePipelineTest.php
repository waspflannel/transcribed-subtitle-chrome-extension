<?php

namespace Tests\Feature;

use App\Ai\Agents\CueAnalysisAgent;
use App\Exceptions\SubtitleProcessingException;
use App\Jobs\AnalyzeSubtitleCueBatch;
use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Models\CachedVideoTranscript;
use App\Models\SubtitleJob;
use App\Models\SubtitleJobArtifact;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeCreatorCaptions;
use App\Services\Subtitles\SubtitleCueBatchProcessor;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Subtitles\SubtitleJobFailureHandler;
use App\Services\Subtitles\SubtitlePartialTrackAssembler;
use App\Services\Subtitles\TimestampedSubtitleTrackGenerator;
use App\Services\Transcription\ElevenLabsScribeTranscriptionService;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use App\Services\Transcription\VideoTranscriptCache;
use App\Services\TranslationAnalysis\CueEnrichmentResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ProgressiveSubtitlePipelineTest extends TestCase
{
    use RefreshDatabase;

    private array $workspaces = [];

    private array $analysisInputs = [];

    private array $transcriptionPayload = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'subtitles.queue.connection' => 'database',
            'ai.providers.eleven.key' => 'fake-key',
            'ai.providers.eleven.url' => 'https://api.elevenlabs.test/v1',
            'ai.providers.eleven.models.transcription.default' => 'scribe_v3',
            'subtitles.enrichment.first_batch_seconds' => 10,
            'subtitles.enrichment.batch_seconds' => 30,
            'subtitles.enrichment.balanced_batches' => true,
        ]);
        Bus::fake();
        Http::preventStrayRequests();
        Http::fake(['api.elevenlabs.test/*' => fn () => Http::response($this->transcriptionPayload)]);
        CueAnalysisAgent::fake(function (string $prompt): array {
            $input = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR);
            $this->analysisInputs[] = $input;

            return ['dialect' => 'unknown', 'cues' => array_map(fn (array $cue): array => [
                ...$cue, 'translatedText' => 'Meaning '.$cue['index'],
                'tokens' => [['index' => 0, 'text' => $cue['sourceText']]],
            ], $input['cues'])];
        })->preventStrayPrompts();
    }

    protected function tearDown(): void
    {
        foreach ($this->workspaces as $runId) {
            SubtitleAudioWorkspace::delete($runId);
        }
        parent::tearDown();
    }

    public function test_pre_extracted_queued_payloads_without_extraction_bounds_still_run(): void
    {
        $queued = new TranscribeSubtitleAudioChunk(1, 0, 1, 'legacy-run', null, 0, 0, null);
        $payload = $queued->__serialize();
        unset($payload['audioEndSeconds']);
        $restored = (new \ReflectionClass(TranscribeSubtitleAudioChunk::class))->newInstanceWithoutConstructor();
        $restored->__unserialize($payload);
        $pipeline = $this->mock(SubtitleGenerationPipeline::class);
        $pipeline->shouldReceive('transcribeAudioChunk')->once()->with(
            1, 'legacy-run', 0, 1, null, 0.0, 0.0, null, $queued->queuedAtMs, null, null,
        );
        $restored->handle($pipeline);
    }

    #[TestWith([0])]
    #[TestWith([20])]
    public function test_opening_cues_are_ready_before_later_audio_is_prepared(int $secondSeconds): void
    {
        $this->mock(YouTubeCreatorCaptions::class)->shouldNotReceive('fetch');
        config([
            'subtitles.audio_preparation.direct_chunks' => true,
            'subtitles.transcription.chunking.first_seconds' => 15,
            'subtitles.transcription.chunking.second_seconds' => $secondSeconds,
            'subtitles.transcription.chunking.min_audio_seconds' => 45,
            'subtitles.transcription.chunking.target_seconds' => 60,
            'subtitles.enrichment.first_batch_max_cues' => 2,
        ]);
        $job = $this->job();
        $this->assertFalse($job->fresh()->use_creator_captions);
        $job->update(['stage' => 'optimizing-audio']);
        $directory = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($directory);
        $source = $directory.'/source.m4a';
        File::put($source, 'fake-audio');
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) {
            $this->assertSame(60, $process->timeout);
            File::put($process->command[array_key_last($process->command)], 'fake-flac');

            return Process::result();
        });
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->optimizeAudioAndDispatchTranscription($job->id, $job->run_id,
            new TemporaryAudioFile($source, $directory, 60, 10, 'audio/mp4'));
        Process::assertNothingRan();
        $members = [];
        Bus::assertBatched(function ($batch) use (&$members, $secondSeconds): bool {
            $members = $batch->jobs->all();

            return count($members) === ($secondSeconds > 0 ? 3 : 2) && $members[0] instanceof TranscribeSubtitleAudioChunk;
        });
        $this->assertSame(17.0, $members[0]->audioEndSeconds);
        $this->assertSame(13.0, $members[1]->audioStartSeconds);
        $this->transcriptionPayload = ['language_code' => 'spa', 'words' => [
            ['text' => 'First.', 'start' => 0.5, 'end' => 2, 'type' => 'word'],
            ['text' => 'Second.', 'start' => 6, 'end' => 8, 'type' => 'word'],
            ['text' => 'Third.', 'start' => 10, 'end' => 11, 'type' => 'word'],
            ['text' => 'edge', 'start' => 14.5, 'end' => 15, 'type' => 'word'],
        ]];
        $members[0]->handle($pipeline);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->contains(fn ($member): bool => $member instanceof AnalyzeSubtitleCueBatch));
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $this->assertGreaterThan(0, $this->preview($job)['readyThroughMs']);
        $this->assertLessThanOrEqual(2, count($this->analysisInputs[0]['cues']));
        $this->assertFileDoesNotExist($directory.'/transcribe-chunk-001.flac');
        $this->assertSame('transcribing', $job->fresh()->stage);
        $this->assertDatabaseCount('subtitle_tracks', 0);
        $this->assertSame(1, $job->events()->where('event', 'audio.chunk_prepared')->count());
        $members[0]->handle($pipeline);
        $pipeline->transcribeAudioChunk($job->id, (string) Str::uuid(), 0, 2,
            $members[0]->chunkAudio, 0, 0, 15, audioEndSeconds: 17);
        Process::assertRanTimes(fn (): bool => true, 1);
        Http::assertSentCount(1);

        // A failed upload retains the shared source for a bounded retry.
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 503)]);
        try {
            $members[1]->handle($pipeline);
            $this->fail('Expected a retryable transcription failure.');
        } catch (SubtitleProcessingException $exception) {
            $this->assertTrue($exception->isTransient());
        }
        $this->assertFileExists($source);
        $this->assertSame('running', $job->fresh()->status);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['language_code' => 'spa', 'words' => [
            ['text' => 'edge', 'start' => 1.5, 'end' => 2, 'type' => 'word'],
            ['text' => 'ends.', 'start' => 2.5, 'end' => 3, 'type' => 'word'],
            ['text' => 'Last.', 'start' => 10, 'end' => 12, 'type' => 'word'],
        ]])]);
        $members[1]->handle($pipeline);
        if ($secondSeconds > 0) {
            $this->assertSame(37.0, $members[1]->audioEndSeconds);
            $this->assertGreaterThan(8_000, $this->preview($job)['cues'][array_key_last($this->preview($job)['cues'])]['endMs']);
            $members[2]->handle($pipeline);
        }
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame('tokenizing', $job->fresh()->stage);
        $this->assertGreaterThan(0, $this->preview($job)['readyThroughMs']);
        $progress = $job->fresh()->progress_percent;
        $pipeline->optimizeAudioAndDispatchTranscription($job->id, $job->run_id,
            new TemporaryAudioFile($source, $directory, 60, 10, 'audio/webm'));
        $this->assertSame('tokenizing', $job->fresh()->stage);
        $this->assertSame($progress, $job->fresh()->progress_percent);
        $this->assertSame('running', $job->fresh()->status);
    }

    public function test_inline_direct_optimization_skips_optimize_job_for_chunked_m4a(): void
    {
        Queue::fake();
        config([
            'subtitles.audio_preparation.inline_direct_optimization' => true,
            'subtitles.audio_preparation.direct_chunks' => true,
            'subtitles.transcription.chunking.min_audio_seconds' => 45,
        ]);
        $job = $this->job();
        $job->update(['stage' => 'preparing', 'progress_percent' => 5]);
        $directory = SubtitleAudioWorkspace::directory($job->run_id);
        $this->workspaces[] = $directory;
        File::ensureDirectoryExists($directory);
        $source = $directory.'/direct-audio.m4a';
        File::put($source, 'fake-m4a');

        $audioSource = $this->mock(\App\Services\Audio\YouTubeAudioSource::class);
        $audioSource->shouldReceive('acquire')->once()->andReturn(
            new TemporaryAudioFile($source, $directory, 90, 10, 'audio/mp4'),
        );

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        Queue::assertNothingPushed();
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->first() instanceof TranscribeSubtitleAudioChunk);
        $this->assertSame('transcribing', $job->fresh()->stage);
    }

    public function test_optimizer_replays_saved_continuation_without_repreparing_audio(): void
    {
        $job = $this->job();
        $audio = new TemporaryAudioFile('never-read', 'never-read', 60, 10, 'audio/webm');
        $store = app(SubtitleJobArtifactStore::class);
        $store->putTranscriptionPlan($job, [
            'audio' => get_object_vars($audio),
            'chunks' => [['audioStartSeconds' => 0, 'nominalStartSeconds' => 0, 'nominalEndSeconds' => null]],
            'startedAtMs' => 123,
            'dispatched' => false,
        ]);
        Process::preventStrayProcesses();
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->optimizeAudioAndDispatchTranscription($job->id, $job->run_id, $audio);
        Bus::assertBatchCount(1);
        $this->assertTrue($store->transcriptionPlan($job)['dispatched']);
        $pipeline->optimizeAudioAndDispatchTranscription($job->id, $job->run_id, $audio);
        Bus::assertBatchCount(1);
        $this->assertSame('transcribing', $job->fresh()->stage);
    }

    public function test_optimizer_keeps_audio_when_the_run_advances_during_preparation(): void
    {
        config(['subtitles.audio_preparation.direct_chunks' => false]);
        $job = $this->job();
        $job->update(['stage' => 'optimizing-audio']);
        $directory = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($directory);
        $source = $directory.'/source.webm';
        File::put($source, 'fake-audio');
        $audio = new TemporaryAudioFile($source, $directory, 60, 10, 'audio/webm');
        $this->partialMock(ElevenLabsScribeTranscriptionService::class)->shouldReceive('prepareAudio')->once()
            ->andReturnUsing(function () use ($job, $audio): TemporaryAudioFile {
                $job->update(['stage' => 'transcribing', 'progress_percent' => 65]);

                return $audio;
            });

        app(SubtitleGenerationPipeline::class)->optimizeAudioAndDispatchTranscription($job->id, $job->run_id, $audio);

        $this->assertSame('transcribing', $job->fresh()->stage);
        $this->assertSame(65, $job->fresh()->progress_percent);
        $this->assertFileExists($source);
        Bus::assertBatchCount(0);
        Http::assertNothingSent();
    }

    public function test_failure_during_chunk_preparation_prevents_upload_and_cleans_the_workspace(): void
    {
        $job = $this->job();
        $job->update(['stage' => 'preparing', 'progress_percent' => 5]);
        $directory = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($directory);
        $source = $directory.'/source.m4a';
        File::put($source, 'fake-audio');
        $audio = new TemporaryAudioFile($source, $directory, 60, 10, 'audio/mp4');
        $this->partialMock(ScribeAudioChunker::class, function ($mock) use ($job, $audio): void {
            $mock->shouldReceive('extractChunk')->once()->andReturnUsing(function () use ($job, $audio): TemporaryAudioFile {
                app(SubtitleJobFailureHandler::class)->failJob($job->id, 'transcribing',
                    SubtitleProcessingException::transcriptionFailed(), $job->run_id);

                return $audio;
            });
        });
        $member = new TranscribeSubtitleAudioChunk($job->id, 0, 2, $job->run_id,
            $audio, 0, 0, 15,
            nextAudioStartSeconds: 13, audioEndSeconds: 17);
        $member->handle(app(SubtitleGenerationPipeline::class));
        Http::assertNothingSent();
        $this->assertDatabaseCount('subtitle_job_artifacts', 0);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function test_slow_transcription_retries_refresh_the_watchdog_but_abandoned_attempts_still_expire(): void
    {
        $this->travelTo(now()->startOfSecond());
        config([
            'subtitles.stalled_job.enabled' => true,
            'subtitles.stalled_job.stage_timeout_seconds.transcribing' => 1200,
            'subtitles.stalled_job.slack_seconds' => 120,
        ]);
        $job = $this->job();
        $this->transcribe($job, 0);
        $originalStart = now()->copy();
        Http::swap(new Factory);
        Http::fake(['*' => function () use ($job) {
            $this->travel(600)->seconds();
            $this->artisan('subtitles:fail-stalled-jobs')->assertSuccessful();
            $this->assertSame('running', $job->fresh()->status);
            $this->assertDirectoryExists(SubtitleAudioWorkspace::directory($job->run_id));

            return Http::response([], 503);
        }]);

        foreach ([0, 1, 3] as $backoff) {
            $this->travel($backoff)->seconds();
            $attemptStart = now()->copy();
            try {
                $this->transcribe($job, 1);
                $this->fail('Expected a retryable provider failure.');
            } catch (SubtitleProcessingException $exception) {
                $this->assertTrue($exception->isTransient());
            }
            $this->assertTrue($job->fresh()->updated_at->equalTo($attemptStart));
        }
        $this->assertTrue(now()->greaterThan($originalStart->addSeconds(1320)));
        $this->assertTrue(app(SubtitleJobArtifactStore::class)->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));

        $this->travel(721)->seconds();
        $this->artisan('subtitles:fail-stalled-jobs')->assertSuccessful();
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertDirectoryDoesNotExist(SubtitleAudioWorkspace::directory($job->run_id));
    }

    public function test_transient_chunk_failure_preserves_completed_work_and_retries_only_the_missing_chunk(): void
    {
        $job = $this->job();
        $store = app(SubtitleJobArtifactStore::class);
        $this->transcribe($job, 0);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 503)]);
        try {
            $this->transcribe($job, 1);
            $this->fail('Expected transient error.');
        } catch (SubtitleProcessingException $exception) {
            $this->assertTrue($exception->isTransient());
        }
        $this->assertSame('running', $job->fresh()->status);
        $this->assertTrue($store->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        $this->assertDirectoryExists(SubtitleAudioWorkspace::directory($job->run_id));
        Http::swap(new Factory);
        Http::fake(['*' => fn () => Http::response($this->transcriptionPayload)]);
        $this->transcribe($job, 1);
        $this->assertTrue($store->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 1));
        $this->assertSame(2, $job->events()->where('event', 'provider.transcription_chunk_completed')->count());
        $queueJob = new TranscribeSubtitleAudioChunk($job->id, 2, 3, $job->run_id, null, 0, 0, null);
        $this->assertSame(3, $queueJob->maxExceptions);
        $this->assertSame([1, 3], $queueJob->backoff());
        $queueJob->failed(SubtitleProcessingException::providerUnavailable());
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertFalse($store->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        $this->assertDirectoryDoesNotExist(SubtitleAudioWorkspace::directory($job->run_id));
    }

    public function test_opening_subtitles_are_analyzed_before_later_audio_and_survive_finalization(): void
    {
        $job = $this->job();
        $pipeline = app(SubtitleGenerationPipeline::class);
        $store = app(SubtitleJobArtifactStore::class);
        $this->transcribe($job, 0);
        $preview = $this->preview($job);
        $this->assertCount(2, $preview['cues']);
        $this->assertSame(0, $preview['readyThroughMs']);
        $this->assertSame('transcribing', $job->fresh()->stage);
        $this->assertFalse($store->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT));

        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $opening = $this->preview($job);
        $this->assertSame(8000, $opening['readyThroughMs']);
        $this->assertSame('Meaning 0', $opening['cues'][0]['translatedText']);
        $this->assertSame('spa', $job->fresh()->detected_source_language);
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertDatabaseCount('subtitle_tracks', 0);

        $this->transcribe($job, 1);
        $expanded = $this->preview($job);
        $this->assertGreaterThan($opening['revision'], $expanded['revision']);
        $this->assertSame($opening['cues'], array_slice($expanded['cues'], 0, 2));
        $this->transcribe($job, 2);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        $this->assertSame('tokenizing', $job->fresh()->stage);
        $this->assertSame('eng', $job->fresh()->detected_source_language);
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertDatabaseCount('subtitle_tracks', 0);

        // Finish later batches first. Coverage must stop at the first gap.
        $batchCount = $store->batchCount($job, SubtitleJobArtifactStore::DRAFT_CUES);
        for ($index = $batchCount - 1; $index >= 1; $index--) {
            app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, $index, $job->run_id);
            if ($index > 1) {
                $this->assertSame(8000, $this->preview($job)['readyThroughMs']);
            }
        }
        $this->assertCount($batchCount, $this->analysisInputs);
        // Replays must not prompt or charge again.
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $this->transcribe($job, 0);
        Http::assertSentCount(3);
        $this->assertSame(3, $job->events()->where('event', 'provider.transcription_chunk_completed')->count());
        $this->assertCount($batchCount, $this->analysisInputs);
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        $job->refresh()->load('track');
        $this->assertSame('completed', $job->status);
        $this->assertSame(0, SubtitleJobArtifact::where('subtitle_job_id', $job->id)->count());
        $this->assertSame($opening['cues'], array_map(
            fn (array $cue): array => Arr::only($cue, array_keys($opening['cues'][0])),
            array_slice($job->track->cues, 0, 2),
        ));
        $this->assertSame(1, $job->events()->where('event', 'delivery.first_cue_available')->count());
        $this->assertSame(1, $job->events()->where('event', 'delivery.first_annotated_cue_available')->count());
    }

    public function test_out_of_order_chunks_wait_for_the_missing_prefix_and_replays_do_not_repeat_uploads(): void
    {
        $job = $this->job();
        $this->transcribe($job, 1);
        $this->assertNull($this->preview($job));
        Bus::assertNothingBatched();
        $this->transcribe($job, 0);
        $preview = $this->preview($job);
        $this->assertGreaterThan(2, count($preview['cues']));
        $lastProgress = $job->fresh()->updated_at;
        $this->travel(60)->seconds();
        $this->transcribe($job, 0);
        $this->assertTrue($job->fresh()->updated_at->equalTo($lastProgress));
        $this->assertSame($preview, $this->preview($job));
        Http::assertSentCount(2);
        Bus::assertBatchCount(1);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_english_intro_does_not_disable_punjabi_translation(bool $translate): void
    {
        $job = $this->job();
        $job->update(['source_language' => 'auto', 'target_language' => 'eng', 'include_translation' => $translate]);
        $this->transcribe($job, 0, ['language_code' => 'eng', 'words' => [
            ['text' => 'Hello.', 'start' => 0.5, 'end' => 1, 'type' => 'word'],
        ]]);
        $this->assertSame('eng', $job->fresh()->detected_source_language);
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $this->assertSame($translate, $this->analysisInputs[0]['includeTranslation']);
        $this->assertSame('auto', $this->analysisInputs[0]['sourceLanguage']);
        $opening = $this->preview($job)['cues'];

        $this->transcribe($job, 1, ['language_code' => 'pan', 'words' => [
            ['text' => 'ਸਤ ਸ੍ਰੀ ਅਕਾਲ.', 'start' => 2, 'end' => 10, 'type' => 'word'],
        ]]);
        $this->transcribe($job, 2, ['words' => []]);
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        $this->assertSame('pan', $job->fresh()->detected_source_language);
        $this->assertSame('pan', CachedVideoTranscript::query()->firstOrFail()->payload['language']);
        foreach (app(SubtitleJobArtifactStore::class)->pendingAnalysisIndexes($job) as $index) {
            app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, $index, $job->run_id);
        }
        $this->assertSame($opening, array_slice($this->preview($job)['cues'], 0, 1));
        $this->assertSame($translate ? 'Meaning 1' : 'ਸਤ ਸ੍ਰੀ ਅਕਾਲ.', $this->preview($job)['cues'][1]['translatedText']);
        foreach ($this->analysisInputs as $input) {
            $this->assertSame('auto', $input['sourceLanguage']);
            $this->assertSame($translate, $input['includeTranslation']);
        }
        Http::assertSentCount(3);
    }

    public function test_silent_opening_chunk_does_not_fail_the_video(): void
    {
        $job = $this->job();
        $this->transcribe($job, 0, ['language_code' => 'spa', 'words' => []]);
        $this->assertNull($this->preview($job));
        $this->transcribe($job, 1);
        $this->assertNotNull($this->preview($job));
        $this->assertSame('running', $job->fresh()->status);
    }

    public function test_symbol_only_transcript_fails_as_no_speech(): void
    {
        $job = $this->job();
        foreach ([0, 1, 2] as $index) {
            $this->transcribe($job, $index, ['language_code' => 'eng', 'words' => [
                ['text' => '♪', 'start' => 0.5, 'end' => 4, 'type' => 'word'],
            ]]);
        }

        try {
            app(SubtitleGenerationPipeline::class)->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
            $this->fail('Expected a no-speech failure.');
        } catch (SubtitleProcessingException $exception) {
            $this->assertSame('no_speech', $exception->context['reason']);
        }

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame('transcription_failed', $job->fresh()->error_code);
        $this->assertSame('No speech was found in this video.', $job->fresh()->error_message);
        $this->assertDatabaseCount('cached_video_transcripts', 0);
    }

    public function test_cached_symbol_only_transcript_fails_as_no_speech(): void
    {
        $job = $this->job();
        $job->update(['stage' => 'preparing', 'source_language' => 'eng']);
        app(VideoTranscriptCache::class)->store($job->youtube_video_id, 'eng',
            new TimestampedTranscript('eng', 60, [new TimestampedTranscriptSegment(1, 4, '♪')], "WEBVTT\n\n"), 60);

        try {
            app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);
            $this->fail('Expected a no-speech failure.');
        } catch (SubtitleProcessingException $exception) {
            $this->assertSame('no_speech', $exception->context['reason']);
        }

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame('transcription_failed', $job->fresh()->error_code);
    }

    public function test_transcript_cache_write_failure_does_not_fail_a_paid_merge(): void
    {
        $job = $this->job();
        foreach ([0, 1, 2] as $index) {
            $this->transcribe($job, $index);
        }
        $this->mock(VideoTranscriptCache::class)->shouldReceive('store')->once()
            ->andThrow(new RuntimeException('Synthetic cache failure.'));
        Log::spy();

        app(SubtitleGenerationPipeline::class)->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));

        $this->assertSame('running', $job->fresh()->status);
        $this->assertSame('tokenizing', $job->fresh()->stage);
        Log::shouldHaveReceived('warning')->with('backend.transcript_cache_write_failed', \Mockery::on(
            fn (array $context): bool => $context['run_id'] === $job->run_id && $context['exception'] === RuntimeException::class,
        ));
    }

    public function test_silent_tail_finalizes_without_an_empty_analysis_batch(): void
    {
        $job = $this->job();
        $this->transcribe($job, 0, ['language_code' => 'eng', 'words' => [
            ['text' => 'Hello.', 'start' => 0.5, 'end' => 1, 'type' => 'word'],
        ]]);
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $this->transcribe($job, 1, ['words' => []]);
        $this->transcribe($job, 2, ['words' => []]);
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        Bus::assertBatchCount(1);
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertSame('completed', $job->fresh()->status);
    }

    public function test_hour_long_analysis_survives_a_crash_during_finalization(): void
    {
        $job = $this->completedAnalysisJob(1200);
        $pipeline = app(SubtitleGenerationPipeline::class);

        // A worker killed mid-publication never commits a half-finished run.
        DB::beginTransaction();
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertSame('completed', $job->fresh()->status);
        DB::rollBack();
        $this->assertSame('tokenizing', $job->fresh()->stage);
        $this->assertSame('running', $job->fresh()->status);
        $this->assertDatabaseCount('subtitle_tracks', 0);

        // The redelivered continuation publishes from the kept analysis.
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertCount(1200, $job->fresh()->track->cues);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('subtitle_job_artifacts', 0);

        // Duplicate continuations remain harmless.
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->travel(8)->minutes();
        $this->artisan('subtitles:fail-stalled-jobs')->assertExitCode(0);
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertDatabaseCount('subtitle_tracks', 1);
    }

    public function test_redelivered_merge_after_its_commit_requeues_pending_analysis(): void
    {
        $job = $this->job();
        foreach ([0, 1, 2] as $index) {
            $this->transcribe($job, $index);
        }
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        $this->assertSame('tokenizing', $job->fresh()->stage);

        Bus::fake(); // The first delivery died before publishing its analysis batch.
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));

        $pending = app(SubtitleJobArtifactStore::class)->pendingAnalysisIndexes($job);
        $this->assertNotSame([], $pending);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->pluck('batchIndex')->all() === $pending);
    }

    public function test_synchronous_finalizer_failure_cleans_artifacts(): void
    {
        $job = $this->completedAnalysisJob();
        $this->mock(TimestampedSubtitleTrackGenerator::class)
            ->shouldReceive('generate')->once()->andThrow(new RuntimeException('Synthetic persistence failure.'));

        try {
            app(SubtitleGenerationPipeline::class)->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
            $this->fail('Expected the finalization failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic persistence failure.', $exception->getMessage());
        }

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame('finalizing', $job->fresh()->stage);
        $this->assertDatabaseCount('subtitle_tracks', 0);
        $this->assertDatabaseCount('subtitle_job_artifacts', 0);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function test_untimed_chunk_tail_waits_until_its_cue_is_stable(bool $silentTail, bool $anchored): void
    {
        $job = $this->job();
        $this->transcribe($job, 0, ['language_code' => 'eng', 'words' => [
            ['text' => 'Earlier.', 'start' => 0.5, 'end' => 1, 'type' => 'word'],
            ['text' => 'Hello.', 'start' => 2, 'end' => 3, 'type' => 'word'],
            ['text' => 'Again.', 'type' => 'word', ...($anchored ? ['start' => 3, 'end' => 3] : [])],
        ]]);
        $opening = $this->preview($job);
        $this->assertSame(['Earlier.'], array_column($opening['cues'], 'sourceText'));
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);

        $this->transcribe($job, 1, ['words' => $silentTail ? [] : [
            ['text' => 'There.', 'start' => 2, 'end' => 3, 'type' => 'word'],
        ]]);
        $this->transcribe($job, 2, ['words' => []]);
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        $this->assertSame('tokenizing', $job->fresh()->stage);
        $store = app(SubtitleJobArtifactStore::class);
        foreach ($store->pendingAnalysisIndexes($job) as $index) {
            app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, $index, $job->run_id);
        }
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $this->assertSame('completed', $job->fresh()->status);
        // A point word after a full stop starts the next sentence, anchored or not.
        $this->assertSame($silentTail ? ['Earlier.', 'Hello. Again.'] : ['Earlier.', 'Hello.', 'Again. There.'],
            array_column($job->fresh()->track->cues, 'sourceText'));
    }

    public function test_overlapping_words_finalize_without_changing_published_cues(): void
    {
        $job = $this->job();
        $this->transcribe($job, 0, ['language_code' => 'ara', 'words' => [
            ['text' => 'Earlier.', 'start' => 0.5, 'end' => 1, 'type' => 'word'],
            ['text' => 'أهلا؟', 'start' => 2, 'end' => 4, 'type' => 'word'],
            ['text' => 'وسهلا.', 'start' => 3, 'end' => 3.5, 'type' => 'word'],
            ['text' => 'Across.', 'start' => 16, 'end' => 17.5, 'type' => 'word'],
            ['text' => 'boundary.', 'start' => 17, 'end' => 19, 'type' => 'word'],
        ]]);
        $this->assertSame(['Earlier.', 'أهلا؟ وسهلا.'], array_column($this->preview($job)['cues'], 'sourceText'));
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        $opening = $this->preview($job)['cues'];

        $this->transcribe($job, 1, ['language_code' => 'ara', 'words' => [
            ['text' => 'Next.', 'start' => 3, 'end' => 5, 'type' => 'word'],
            ['text' => 'contained.', 'start' => 4, 'end' => 4.5, 'type' => 'word'],
        ]]);
        $this->transcribe($job, 2, ['words' => [
            ['text' => 'Final.', 'start' => 2, 'end' => 5, 'type' => 'word'],
            ['text' => 'overlap.', 'start' => 3, 'end' => 4, 'type' => 'word'],
        ]]);
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        foreach (app(SubtitleJobArtifactStore::class)->pendingAnalysisIndexes($job) as $index) {
            app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, $index, $job->run_id);
        }
        $pipeline->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);
        $job->refresh()->load('track');

        $this->assertSame('completed', $job->status);
        $this->assertSame(['Earlier.', 'أهلا؟ وسهلا.', 'Across. boundary.', 'Next. contained.', 'Final. overlap.'], array_column($job->track->cues, 'sourceText'));
        $this->assertSame($opening, array_map(
            fn (array $cue): array => Arr::only($cue, array_keys($opening[0])),
            array_slice($job->track->cues, 0, count($opening)),
        ));
        $this->assertSame([1000, 4000, 19000, 23000, 43000], array_column($job->track->cues, 'endMs'));
    }

    public function test_final_merge_requeues_an_early_analysis_dispatch_lost_after_commit(): void
    {
        $job = $this->job();
        $this->transcribe($job, 0);
        Bus::fake(); // Simulate losing queue publication while durable cues survive.
        $this->transcribe($job, 1);
        $this->transcribe($job, 2);
        app(SubtitleGenerationPipeline::class)->mergeTranscriptAndDispatchAnalysis($job->id, $job->run_id, (int) (microtime(true) * 1000));
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->flatten()->contains(
            fn ($member): bool => $member->batchIndex === 0,
        ));
    }

    #[TestWith(['cancelled', false])]
    #[TestWith(['failed', false])]
    #[TestWith(['running', true])]
    public function test_inactive_runs_cannot_upload_or_extend_their_preview(string $status, bool $replaceRun): void
    {
        $job = $this->job();
        $this->transcribe($job, 0);
        $oldRun = $job->run_id;
        app(SubtitleJobArtifactStore::class)->deleteForJob($job);
        $job->update(['status' => $status, 'run_id' => $replaceRun ? (string) Str::uuid() : $oldRun]);
        $lastProgress = $job->fresh()->updated_at;
        $this->travel(60)->seconds();
        app(SubtitleGenerationPipeline::class)->transcribeAudioChunk($job->id, $oldRun, 1, 3, null, 18, 20, 40);
        $this->assertTrue($job->fresh()->updated_at->equalTo($lastProgress));
        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $oldRun);
        $this->assertNull($this->preview($job));
        $this->assertSame([], $this->analysisInputs);
        Http::assertSentCount(1);
    }

    public function test_published_cues_and_batch_bounds_cannot_be_rewritten(): void
    {
        $job = $this->job();
        $this->transcribe($job, 0);
        $store = app(SubtitleJobArtifactStore::class);
        $cues = $store->cueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES)->cues;
        $cues[0]['sourceText'] = 'A different transcript';
        $this->expectException(SubtitleProcessingException::class);
        $store->appendDraftCues($job, $cues);
    }

    private function completedAnalysisJob(int $cueCount = 1): SubtitleJob
    {
        $job = $this->job();
        $job->update(['stage' => 'tokenizing', 'video_duration_seconds' => $cueCount * 3]);
        $cues = array_map(fn (int $index): array => [
            'cueId' => sprintf('cue-%04d', $index + 1), 'index' => $index,
            'startMs' => $index * 3000, 'endMs' => ($index + 1) * 3000,
            'sourceText' => 'Hello.', 'translatedText' => 'Bonjour.',
            'tokens' => [['index' => 0, 'text' => 'Hello', 'normalizedText' => 'hello']],
        ], range(0, $cueCount - 1));
        $store = app(SubtitleJobArtifactStore::class);
        $store->putTranscript($job, new TimestampedTranscript('eng', $cueCount * 3, [], "WEBVTT\n\n"));
        $store->putCueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES, $cues);
        foreach ($store->pendingAnalysisIndexes($job) as $index) {
            $store->putCueBatchResult($job, SubtitleJobArtifactStore::ANALYZED_CUES, $index,
                new CueEnrichmentResult($store->cueBatch($job, SubtitleJobArtifactStore::DRAFT_CUES, $index)));
        }

        return $job;
    }

    private function job(): SubtitleJob
    {
        $job = SubtitleJob::factory()->create([
            'stage' => 'transcribing', 'progress_percent' => 50, 'video_duration_seconds' => 60,
            'include_translation' => true, 'include_romanization' => false, 'target_language' => 'fra',
        ]);
        $this->withExtensionInstall($job->install_id);
        $this->workspaces[] = $job->run_id;

        return $job;
    }

    private function preview(SubtitleJob $job): ?array
    {
        return app(SubtitlePartialTrackAssembler::class)->assemble($job->fresh());
    }

    private function transcribe(SubtitleJob $job, int $index, ?array $payload = null): void
    {
        $directory = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($directory);
        $path = $directory.'/chunk.flac';
        File::put($path, 'fake-flac');
        $words = [
            [['First.', 0.5, 2], ['Second.', 6, 8], ['Next', 9, 10], ['phrase', 10.2, 11], ['bridge', 18.5, 19.2]],
            [['bridge', 0.5, 1.2], ['continues.', 2.5, 4], ['Middle.', 8, 10], ['unfinished', 16, 17], ['edge', 20.5, 21.2]],
            [['edge', 0.5, 1.2], ['ends.', 2.5, 4], ['Last.', 15, 17]],
        ];
        $this->transcriptionPayload = $payload ?? [
            'language_code' => $index === 0 ? 'spa' : 'eng', 'language_probability' => 0.99,
            'words' => array_map(fn (array $word): array => ['text' => $word[0], 'start' => $word[1], 'end' => $word[2], 'type' => 'word'], $words[$index]),
        ];
        app(SubtitleGenerationPipeline::class)->transcribeAudioChunk(
            $job->id, $job->run_id, $index, 3,
            new TemporaryAudioFile($path, $directory, 24, 9, 'audio/flac'),
            $index === 0 ? 0 : $index * 20 - 2, $index * 20, $index === 2 ? null : ($index + 1) * 20,
            nextAudioStartSeconds: $index === 2 ? null : ($index + 1) * 20 - 2,
        );
    }
}
