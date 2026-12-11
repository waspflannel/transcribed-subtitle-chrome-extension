<?php

namespace App\Services\Subtitles;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\InstanceSettings;
use App\Services\Transcription\CohereLanguageSupport;
use App\Support\ProviderEndpointUrl;
use Closure;
use Illuminate\Cache\Limiters\LimiterTimeoutException;
use Illuminate\Support\Facades\Cache;

/** Bounds local CLI sessions and loopback inference servers across HTTP and queue workers. */
final class ProviderAdmission
{
    public function run(string $provider, ?SubtitleJob $job, Closure $request): mixed
    {
        if (! CohereLanguageSupport::isCohereProvider($provider)) {
            app(InstanceSettings::class)->requireProviderKey($provider);
        }
        $activeRequest = function () use ($job, $request): mixed {
            if ($job !== null && ! SubtitleJob::query()->whereKey($job->id)->where('run_id', $job->run_id)
                ->whereIn('status', ['running', 'completed'])->exists()) {
                throw new SubtitleProcessingException('generation_cancelled', 'Generation is no longer active.', 409, ['reason' => 'inactive_run']);
            }

            return $request();
        };
        $limit = $this->concurrencyLimit($provider);
        if ($limit === null) {
            return $activeRequest();
        }

        $cache = Cache::store(SubtitleQueue::concurrencyCacheStore());
        $lease = max((int) config('subtitles.providers.lease_seconds', 660),
            (int) config('subtitles.enrichment.timeout_seconds', 120) + 60,
            (int) config('subtitles.transcription.timeout_seconds', 600) + 60);
        $blockSeconds = $this->blockSeconds($provider);
        try {
            return $cache->funnel('subtitle-provider:concurrency:'.$provider.':')
                ->limit($limit)
                ->releaseAfter($lease)
                ->block($blockSeconds)
                ->sleep(50)
                ->then($activeRequest);
        } catch (LimiterTimeoutException) {
            throw SubtitleProcessingException::rateLimited(context: ['reason' => 'provider_admission', 'retry_after_seconds' => max(1, (int) config('subtitles.providers.release_delay_seconds', 2))]);
        }
    }

    private function blockSeconds(string $provider): int
    {
        if (! $this->isLoopbackProvider($provider)) {
            return 0;
        }

        if (app()->runningUnitTests() && ! config('subtitles.providers.allow_block_in_tests', false)) {
            return 0;
        }

        return max(0, (int) config('subtitles.providers.local_block_seconds', 5));
    }

    private function isLoopbackProvider(string $provider): bool
    {
        if ($provider === 'openai_compatible' && ProviderEndpointUrl::isLoopback(config('ai.providers.openai_compatible.url'))) {
            return true;
        }

        if ($provider === 'whisper_compatible' && ProviderEndpointUrl::isLoopback(config('ai.providers.whisper_compatible.url'))) {
            return true;
        }

        return CohereLanguageSupport::isCohereProvider($provider);
    }

    private function concurrencyLimit(string $provider): ?int
    {
        if (in_array($provider, ['codex', 'claude'], true)) {
            return max(1, (int) config('subtitles.providers.'.$provider.'_concurrency', 3));
        }
        if ($provider === 'openai_compatible' && ProviderEndpointUrl::isLoopback(config('ai.providers.openai_compatible.url'))) {
            return max(1, (int) config('subtitles.providers.local_llm_concurrency', 2));
        }
        if ($provider === 'whisper_compatible' && ProviderEndpointUrl::isLoopback(config('ai.providers.whisper_compatible.url'))) {
            return max(1, (int) config('subtitles.providers.local_transcription_concurrency', 1));
        }
        if (CohereLanguageSupport::isCohereProvider($provider)) {
            return max(1, (int) config('subtitles.cohere.max_inflight', 4));
        }

        return null;
    }
}
