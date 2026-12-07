<?php

namespace Tests\Feature;

use App\Ai\Agents\CueAnalysisAgent;
use App\Ai\Agents\LyricsAlignmentAgent;
use App\Jobs\RefineSubtitleTrackJob;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\Audio\YouTubeCreatorCaptions;
use App\Services\InstanceSettings;
use App\Services\Subtitles\SubtitleRefinementPipeline;
use App\Services\Text\LocalCueRomanizer;
use App\Services\Text\LocalCueTokenizer;
use App\Services\TranslationAnalysis\FastTranslationModelSelector;
use App\Services\TranslationAnalysis\StreamingCompactTranslationService;
use App\Support\ProviderEndpointUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BranchReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ProviderEndpointUrl::setDnsResolver(null);
        parent::tearDown();
    }

    public function test_provider_endpoint_url_rejects_non_canonical_ips_traversal_and_private_dns(): void
    {
        $this->assertFalse(ProviderEndpointUrl::isValid('https://0177.0.0.1/v1'));
        $this->assertFalse(ProviderEndpointUrl::isValid('https://0x7f.0.0.1/v1'));
        $this->assertFalse(ProviderEndpointUrl::isValid('https://127.1/v1'));
        $this->assertFalse(ProviderEndpointUrl::isValid('https://[64:ff9b::a9fe:a9fe]/v1'));
        $this->assertFalse(ProviderEndpointUrl::isValid('https://[::ffff:127.0.0.1]/v1'));
        $this->assertFalse(ProviderEndpointUrl::isValid('https://example.com/v1/../admin'));
        $this->assertTrue(ProviderEndpointUrl::isValid('https://api.example.com/v1'));

        ProviderEndpointUrl::setDnsResolver(static fn (string $host): array => ['10.0.0.5']);
        $this->assertFalse(ProviderEndpointUrl::resolveAndValidate('https://rebound.example.com/v1'));

        ProviderEndpointUrl::setDnsResolver(static fn (string $host): array => ['93.184.216.34']);
        $resolved = ProviderEndpointUrl::resolveAndValidate('https://api.example.com/v1');
        $this->assertIsArray($resolved);
        $this->assertSame('93.184.216.34', $resolved['ip']);
    }

    public function test_instance_settings_clears_api_key_when_custom_endpoint_origin_changes(): void
    {
        $settings = app(InstanceSettings::class);
        $settings->update([
            'providers' => [
                'openai_compatible' => [
                    'apiKey' => 'secret-origin-a',
                    'baseUrl' => 'https://provider-a.example.com/v1',
                    'model' => 'llama-3',
                    'label' => 'Provider A',
                ],
            ],
        ]);

        $this->assertSame('secret-origin-a', config('ai.providers.openai_compatible.key'));

        $updated = $settings->update([
            'providers' => [
                'openai_compatible' => [
                    'baseUrl' => 'https://provider-b.example.com/v1',
                    'model' => 'llama-3',
                ],
            ],
        ]);

        $this->assertFalse($updated['providers']['openai_compatible']['configured']);
        $this->assertNull(config('ai.providers.openai_compatible.key'));
    }

    public function test_fast_selector_stays_within_job_provider_and_skips_cli_providers(): void
    {
        config([
            'ai.providers.cerebras.key' => 'cerebras-key',
            'ai.providers.groq.key' => 'groq-key',
            'ai.providers.groq.models.text.default' => 'openai/gpt-oss-120b',
        ]);

        $groqJob = SubtitleJob::factory()->create([
            'ai_provider' => 'groq',
            'ai_model' => 'openai/gpt-oss-120b',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'include_translation' => true,
        ]);

        $selection = app(FastTranslationModelSelector::class)->select($groqJob);
        $this->assertSame('groq', $selection->provider);
        $this->assertSame('openai/gpt-oss-120b', config('ai.providers.groq.models.text.default'));

        $codexJob = SubtitleJob::factory()->create([
            'ai_provider' => 'codex',
            'ai_model' => 'gpt-5-codex',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'include_translation' => true,
        ]);
        $cues = [['cueId' => 'cue-0001', 'index' => 0, 'startMs' => 0, 'endMs' => 1000, 'sourceText' => 'Bonjour']];
        $this->assertSame([], app(StreamingCompactTranslationService::class)->translateBatch($codexJob, $cues));

        $cueAgent = new CueAnalysisAgent('eng', true, false);
        $cueAgent->selectedProvider = 'deepseek';
        $this->assertSame(8192, $cueAgent->maxTokens());

        $lyricsAgent = new LyricsAlignmentAgent(500);
        $lyricsAgent->selectedProvider = 'deepseek';
        $this->assertSame(8192, $lyricsAgent->maxTokens());
    }

    public function test_refinement_preserves_word_cards_and_stalled_command_recovers_refining_jobs(): void
    {
        $job = SubtitleJob::factory()->create([
            'status' => 'completed',
            'stage' => 'finalizing',
            'progress_percent' => 100,
            'source_language' => 'fra',
            'target_language' => 'eng',
            'include_translation' => true,
            'include_romanization' => false,
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'refinement_run_id' => 'run-refine-1',
            'updated_at' => now()->subMinutes(20),
        ]);

        $track = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $job->id,
            'youtube_video_id' => $job->youtube_video_id,
            'source_language' => 'fra',
            'target_language' => 'eng',
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'cues' => [[
                'cueId' => 'cue-0001',
                'index' => 0,
                'startMs' => 0,
                'endMs' => 2000,
                'sourceText' => 'Bonjour monde',
                'translatedText' => 'Hello world fast',
                'tokens' => [
                    [
                        'index' => 0,
                        'text' => 'Bonjour',
                        'normalizedText' => 'bonjour',
                        'wordCard' => ['lemma' => 'bonjour', 'translation' => 'hello'],
                    ],
                    ['index' => 1, 'text' => 'monde', 'normalizedText' => 'monde'],
                ],
            ]],
        ]);

        CueAnalysisAgent::fake([[
            'cues' => [[
                'cueId' => 'cue-0001',
                'index' => 0,
                'translatedText' => 'Hello world refined',
                'tokens' => [
                    ['index' => 0, 'text' => 'Bonjour'],
                    ['index' => 1, 'text' => 'monde'],
                ],
            ]],
        ]]);

        app(SubtitleRefinementPipeline::class)->refine($job->id, 'run-refine-1');
        $track->refresh();
        $this->assertSame('refined', $track->quality_tier);
        $this->assertSame('hello', $track->cues[0]['tokens'][0]['wordCard']['translation'] ?? null);

        // Stalled refinement recovery + failed() hook.
        $stalledJob = SubtitleJob::factory()->create([
            'status' => 'completed',
            'stage' => 'finalizing',
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'refinement_run_id' => 'run-stalled-1',
            'updated_at' => now()->subMinutes(30),
        ]);
        $stalledTrack = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $stalledJob->id,
            'youtube_video_id' => $stalledJob->youtube_video_id,
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
        ]);

        $this->artisan('subtitles:fail-stalled-jobs')->assertExitCode(0);
        $this->assertSame('failed', $stalledJob->fresh()->refinement_status);
        $this->assertSame('failed', $stalledTrack->fresh()->refinement_status);

        $failedJob = SubtitleJob::factory()->create([
            'status' => 'completed',
            'refinement_status' => 'refining',
            'refinement_run_id' => 'run-failed-hook',
        ]);
        $failedTrack = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $failedJob->id,
            'youtube_video_id' => $failedJob->youtube_video_id,
            'refinement_status' => 'refining',
        ]);
        (new RefineSubtitleTrackJob($failedJob->id, 'run-failed-hook'))->failed(new \RuntimeException('Worker killed'));
        $this->assertSame('failed', $failedJob->fresh()->refinement_status);
        $this->assertSame('failed', $failedTrack->fresh()->refinement_status);
    }

    public function test_local_tokenizer_preserves_words_with_variation_selector_emoji_and_romanizer_skips_jpn_yue_pinyin(): void
    {
        config(['subtitles.two_speed.sidecar_nlp_enabled' => false]);

        $tokens = app(LocalCueTokenizer::class)->tokenize('Hello world ❤️', 'eng');
        $this->assertSame(['Hello', 'world'], array_column($tokens, 'text'));

        $romanizer = app(LocalCueRomanizer::class);
        $this->assertNull($romanizer->romanize('今日はいい天気ですね', 'jpn'));
        $this->assertNull($romanizer->romanize('今日天氣好好', 'yue'));
    }

    public function test_creator_captions_strips_control_bytes_and_preserves_dialogue_inside_opening_banner(): void
    {
        $vtt = <<<'VTT'
WEBVTT

00:00.000 --> 00:20.000
Opening&#x00; Banner

00:02.000 --> 00:05.000
First dialogue line

00:06.000 --> 00:09.000
Second dialogue line
VTT;

        $transcript = app(YouTubeCreatorCaptions::class)->parseTimedCues($vtt, 'eng');
        $this->assertNotNull($transcript);
        $this->assertCount(3, $transcript->segments);
        $this->assertStringNotContainsString("\x00", $transcript->segments[0]->text);
        $this->assertSame('Opening Banner', $transcript->segments[0]->text);
        $this->assertSame(2.0, $transcript->segments[0]->endSeconds);
        $this->assertSame('First dialogue line', $transcript->segments[1]->text);
        $this->assertSame('Second dialogue line', $transcript->segments[2]->text);
    }

    public function test_prefetch_builds_canonical_url_server_side_ignoring_client_youtube_url(): void
    {
        config()->set('subtitles.prefetch.enabled', true);

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->with('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
            ->andReturn([['duration' => 120, 'ext' => 'm4a', 'vcodec' => 'none'], 120]);
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->postJson('/v1/prefetch', [
                'youtubeVideoId' => 'dQw4w9WgXcQ',
                'youtubeUrl' => 'http://169.254.169.254/latest/meta-data',
            ])
            ->assertOk()
            ->assertJsonPath('cached', true);
    }
}
