<?php

namespace App\Services\Subtitles;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\InstanceSettings;
use App\Support\ProviderEndpointUrl;
use Closure;
use Illuminate\Cache\Limiters\LimiterTimeoutException;
use Illuminate\Support\Facades\Cache;

/** Bounds local CLI sessions sharing login files across HTTP and queue workers. */
final class ProviderAdmission
{
    public function run(string $provider, ?SubtitleJob $job, Closure $request): mixed
    {
        if (! in_array($provider, ['cohere_local', 'local_fast_translator', 'local_hy_translator'], true)) {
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
        try {
            return $cache->funnel('subtitle-provider:concurrency:'.$provider.':')
                ->limit($limit)
                ->releaseAfter($lease)->block(0)->then($activeRequest);
        } catch (LimiterTimeoutException) {
            throw SubtitleProcessingException::rateLimited(context: ['reason' => 'provider_admission', 'retry_after_seconds' => max(1, (int) config('subtitles.providers.release_delay_seconds', 2))]);
        }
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
        if ($provider === 'cohere_local') {
            return max(1, (int) config('subtitles.cohere.max_inflight', 4));
        }
        if ($provider === 'local_fast_translator') {
            return max(1, (int) config('subtitles.two_speed.local_translator.max_inflight', 2));
        }
        if ($provider === 'local_hy_translator') {
            return max(1, (int) config('subtitles.two_speed.local_hy_translator.max_inflight', 2));
        }

        return null;
    }
}
