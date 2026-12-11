<?php

namespace Tests\Feature;

use App\Ai\Agents\CompactTranslationAgent;
use App\Ai\Agents\CueAnalysisAgent;
use App\Ai\Agents\EditedCueAgent;
use App\Jobs\RefineSubtitleTrackJob;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\Subtitles\LyricsCorrectionService;
use App\Services\Subtitles\SubtitleCueBatchProcessor;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Subtitles\SubtitleRefinementPipeline;
use App\Services\Text\LocalCueRomanizer;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TwoSpeedEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.two_speed.enabled' => true,
            'subtitles.two_speed.refinement_enabled' => true,
            'subtitles.two_speed.sidecar_nlp_enabled' => false,
            'ai.providers.openai.key' => 'test-openai-key',
        ]);
    }

    public function test_two_speed_enrichment_produces_fast_track_and_refines_in_background(): void
    {
        Queue::fake([RefineSubtitleTrackJob::class]);

        $job = SubtitleJob::factory()->create([
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => false,
            'include_translation' => true,
            'transcript_source' => 'browser_captions',
        ]);

        $transcript = new TimestampedTranscript(
            language: 'fra',
            durationSeconds: 4.0,
            segments: [
                new TimestampedTranscriptSegment(0.5, 3.5, 'Bonjour tout le monde'),
            ],
            webVtt: "WEBVTT\n\n00:00:00.500 --> 00:00:03.500\nBonjour tout le monde\n",
        );

        $artifacts = app(SubtitleJobArtifactStore::class);
        $artifacts->putTranscript($job, $transcript);
        $artifacts->putCueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 500,
            'endMs' => 3500,
            'sourceText' => 'Bonjour tout le monde',
            'translatedText' => '',
            'tokens' => [],
        ]]);

        CompactTranslationAgent::fake([
            "0\tHello everyone fast\n",
        ]);

        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        app(SubtitleGenerationPipeline::class)->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);

        $job->refresh();
        $track = $job->track()->firstOrFail();

        $this->assertSame('completed', $job->status);
        $this->assertSame('fast', $job->quality_tier);
        $this->assertSame('refining', $job->refinement_status);
        $this->assertNotNull($job->refinement_run_id);
        $this->assertSame('fast', $track->quality_tier);
        $this->assertSame('refining', $track->refinement_status);
        $this->assertSame('Hello everyone fast', $track->cues[0]['translatedText']);
        $this->assertSame(['Bonjour', 'tout', 'le', 'monde'], array_column($track->cues[0]['tokens'], 'text'));

        Queue::assertPushed(RefineSubtitleTrackJob::class, function (RefineSubtitleTrackJob $queued) use ($job): bool {
            return $queued->subtitleJobId === $job->id && $queued->refinementRunId === $job->refinement_run_id;
        });

        CueAnalysisAgent::fake([[
            'cues' => [[
                'cueId' => 'cue-0001',
                'index' => 0,
                'translatedText' => 'Hello everyone refined',
                'romanization' => null,
                'tokens' => [
                    ['index' => 0, 'text' => 'Bonjour'],
                    ['index' => 1, 'text' => 'tout'],
                    ['index' => 2, 'text' => 'le'],
                    ['index' => 3, 'text' => 'monde'],
                ],
            ]],
        ]]);

        app()->call([
            new RefineSubtitleTrackJob($job->id, (string) $job->refinement_run_id),
            'handle',
        ]);

        $job->refresh();
        $track->refresh();

        $this->assertSame('refined', $job->quality_tier);
        $this->assertSame('completed', $job->refinement_status);
        $this->assertNull($job->refinement_run_id);
        $this->assertSame('refined', $track->quality_tier);
        $this->assertSame('completed', $track->refinement_status);
        $this->assertSame('cue-0001', $track->cues[0]['cueId']);
        $this->assertSame(500, $track->cues[0]['startMs']);
        $this->assertSame(3500, $track->cues[0]['endMs']);
        $this->assertSame('Hello everyone refined', $track->cues[0]['translatedText']);
    }

    public function test_quick_fix_cancels_active_refinement_and_prevents_stale_overwrite(): void
    {
        $job = SubtitleJob::factory()->create([
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'completed',
            'stage' => 'finalizing',
            'progress_percent' => 100,
            'include_romanization' => false,
            'include_translation' => true,
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'refinement_run_id' => 'refinement-run-1',
        ]);

        $track = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $job->id,
            'youtube_video_id' => $job->youtube_video_id,
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'cues' => [[
                'cueId' => 'cue-0001',
                'index' => 0,
                'startMs' => 500,
                'endMs' => 3500,
                'sourceText' => 'Bonjour monde',
                'translatedText' => 'Hello world',
                'tokens' => [
                    ['index' => 0, 'text' => 'Bonjour', 'normalizedText' => 'bonjour'],
                    ['index' => 1, 'text' => 'monde', 'normalizedText' => 'monde'],
                ],
            ]],
        ]);

        EditedCueAgent::fake(function (string $prompt): array {
            $cue = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR)['cues'][0];

            return [
                'translatedText' => 'Good morning world',
                'cues' => [[
                    ...$cue,
                    'romanization' => null,
                    'tokens' => array_map(
                        fn (array $token): array => [...$token, 'translation' => 'meaning', 'gloss' => 'meaning'],
                        $cue['tokens'],
                    ),
                ]],
            ];
        });

        $updatedTrack = app(LyricsCorrectionService::class)->quickFix($job, 'cue-0001', 0, [
            'expectedTrackId' => $track->public_id,
            'text' => 'Salut',
        ]);

        $job->refresh();
        $this->assertSame('cancelled', $job->refinement_status);
        $this->assertNull($job->refinement_run_id);
        $this->assertSame('Salut monde', $updatedTrack->cues[0]['sourceText']);

        CueAnalysisAgent::fake();
        app()->call([new RefineSubtitleTrackJob($job->id, 'refinement-run-1'), 'handle']);
        CueAnalysisAgent::assertNeverPrompted();

        $updatedTrack->refresh();
        $this->assertSame('Salut monde', $updatedTrack->cues[0]['sourceText']);
    }

    public function test_speed_1_skips_icu_abjad_garbage_and_uses_compact_translation_romanization(): void
    {
        $romanizer = app(LocalCueRomanizer::class);
        $this->assertNull($romanizer->romanize('حزين الوقت في غيابك', 'ara'));
        $this->assertNull($romanizer->romanize('حزين الوقت في غيابك', 'eng'));

        $job = SubtitleJob::factory()->create([
            'source_language' => 'auto',
            'detected_source_language' => 'ara',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => true,
            'include_translation' => true,
        ]);

        CompactTranslationAgent::fake([
            "0\tThe days are sad when you're gone\tḥazīn il-wagt fī ghiyābik\n",
        ]);

        $result = app(SubtitleRefinementPipeline::class)->buildFastCues($job, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 2500,
            'sourceText' => 'حزين الوقت في غيابك',
            'translatedText' => '',
            'tokens' => [],
        ]]);

        $this->assertSame("The days are sad when you're gone", $result->cues[0]['translatedText']);
        $this->assertSame('ḥazīn il-wagt fī ghiyābik', $result->cues[0]['romanization']);
    }

    public function test_speed_1_calls_sidecar_nlp_once_per_batch_without_per_cue_romanization_retries(): void
    {
        config([
            'subtitles.two_speed.sidecar_nlp_enabled' => true,
            'subtitles.two_speed.sidecar_nlp_in_tests' => true,
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
        ]);

        Http::fake([
            '127.0.0.1:8787/v1/nlp/prepare' => Http::response([
                'cues' => [
                    ['cueId' => 'cue-0001', 'index' => 0, 'tokens' => [['index' => 0, 'text' => '你好']]],
                    ['cueId' => 'cue-0002', 'index' => 1, 'tokens' => [['index' => 0, 'text' => '歡迎']]],
                    ['cueId' => 'cue-0003', 'index' => 2, 'tokens' => [['index' => 0, 'text' => '多謝']]],
                ],
            ]),
        ]);

        // Spaced non-sidecar-romanized scripts (like Arabic) skip /v1/nlp/prepare completely.
        $arabicJob = SubtitleJob::factory()->create([
            'source_language' => 'auto',
            'detected_source_language' => 'ara',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => true,
            'include_translation' => true,
        ]);

        CompactTranslationAgent::fake([
            "0\tHello\tmarḥaba\n1\tWelcome\tahlan\n2\tThanks\tshukran\n",
            "0\tHello\tnei5 hou2\n1\tWelcome\tfun1 jing4\n2\tThanks\tdo1 ze6\n",
        ]);

        $arabicResult = app(SubtitleRefinementPipeline::class)->buildFastCues($arabicJob, [
            ['cueId' => 'cue-0001', 'index' => 0, 'startMs' => 0, 'endMs' => 1000, 'sourceText' => 'مرحبا', 'translatedText' => '', 'tokens' => []],
            ['cueId' => 'cue-0002', 'index' => 1, 'startMs' => 1000, 'endMs' => 2000, 'sourceText' => 'أهلا', 'translatedText' => '', 'tokens' => []],
            ['cueId' => 'cue-0003', 'index' => 2, 'startMs' => 2000, 'endMs' => 3000, 'sourceText' => 'شكرا', 'translatedText' => '', 'tokens' => []],
        ]);

        Http::assertNothingSent();
        $this->assertSame('marḥaba', $arabicResult->cues[0]['romanization']);
        $this->assertSame('shukran', $arabicResult->cues[2]['romanization']);

        // Unspaced non-sidecar-romanized scripts (like Cantonese) call /v1/nlp/prepare once per batch
        // for tokenization without issuing per-cue romanization retries.
        $cantoneseJob = SubtitleJob::factory()->create([
            'source_language' => 'auto',
            'detected_source_language' => 'yue',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => true,
            'include_translation' => true,
        ]);

        $cantoneseResult = app(SubtitleRefinementPipeline::class)->buildFastCues($cantoneseJob, [
            ['cueId' => 'cue-0001', 'index' => 0, 'startMs' => 0, 'endMs' => 1000, 'sourceText' => '你好', 'translatedText' => '', 'tokens' => []],
            ['cueId' => 'cue-0002', 'index' => 1, 'startMs' => 1000, 'endMs' => 2000, 'sourceText' => '歡迎', 'translatedText' => '', 'tokens' => []],
            ['cueId' => 'cue-0003', 'index' => 2, 'startMs' => 2000, 'endMs' => 3000, 'sourceText' => '多謝', 'translatedText' => '', 'tokens' => []],
        ]);

        Http::assertSentCount(1);
        $this->assertSame('nei5 hou2', $cantoneseResult->cues[0]['romanization']);
        $this->assertSame('do1 ze6', $cantoneseResult->cues[2]['romanization']);
    }
}
