<?php

namespace App\Services\Subtitles;

use Closure;
use Generator;
use Illuminate\Support\Facades\Redis;
use Predis\Client as PredisClient;
use Throwable;

/**
 * Publishes lightweight job wakeup notifications over Redis Pub/Sub so SSE
 * listeners receive partial cues and stage transitions in milliseconds instead
 * of waiting for 1-second Postgres polling ticks.
 */
class SubtitleJobEventBus
{
    public function channel(string $publicJobId): string
    {
        return 'subtitle-job:'.$publicJobId;
    }

    public function publish(string $publicJobId): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            Redis::connection('default')->publish($this->channel($publicJobId), (string) hrtime(true));
        } catch (Throwable) {
            // Best-effort wakeup: SSE streams still poll on timeout and recover cleanly.
        }
    }

    /**
     * Streams distinct job snapshots as SSE events for up to $maxSeconds.
     *
     * @param  Closure(): array<string, mixed>  $snapshotFetcher
     * @return Generator<int, string>
     */
    public function streamUpdates(string $publicJobId, Closure $snapshotFetcher, int $maxSeconds = 20): Generator
    {
        $previous = null;
        $emitIfChanged = static function () use ($snapshotFetcher, &$previous): array {
            $payload = $snapshotFetcher();
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
            $changed = $encoded !== $previous;
            if ($changed) {
                $previous = $encoded;
            }
            $terminal = ! in_array($payload['status'] ?? null, ['queued', 'running'], true);

            return [$changed ? $encoded : null, $terminal];
        };

        [$initial, $terminal] = $emitIfChanged();
        if ($initial !== null) {
            yield $initial;
        }
        if ($terminal) {
            return;
        }

        if ($this->enabled() && ($client = $this->subscriberClient()) !== null) {
            yield from $this->streamWithPubSub($client, $publicJobId, $emitIfChanged, $maxSeconds);

            return;
        }

        $maxTicks = max(1, $maxSeconds * 5);
        for ($tick = 1; $tick < $maxTicks && ! connection_aborted(); $tick++) {
            usleep(200_000);
            [$update, $terminal] = $emitIfChanged();
            if ($update !== null) {
                yield $update;
            }
            if ($terminal) {
                break;
            }
        }
    }

    /**
     * @param  Closure(): array{0: ?string, 1: bool}  $emitIfChanged
     * @return Generator<int, string>
     */
    private function streamWithPubSub(
        PredisClient $client,
        string $publicJobId,
        Closure $emitIfChanged,
        int $maxSeconds,
    ): Generator {
        $deadline = microtime(true) + $maxSeconds;
        $channel = $this->channel($publicJobId);

        try {
            $pubsub = $client->pubSubLoop();
            $pubsub->subscribe($channel);

            // Check once immediately after subscribing in case an update landed
            // between the initial snapshot and SUBSCRIBE completing.
            [$caughtUp, $terminal] = $emitIfChanged();
            if ($caughtUp !== null) {
                yield $caughtUp;
            }
            if ($terminal) {
                $pubsub->unsubscribe();

                return;
            }

            while (microtime(true) < $deadline && ! connection_aborted()) {
                try {
                    $message = $pubsub->current();
                    if ($message === null) {
                        usleep(20_000);
                        $pubsub->next();

                        continue;
                    }
                    $kind = is_object($message) ? ($message->kind ?? null) : null;
                    if ($kind === 'message') {
                        [$update, $terminal] = $emitIfChanged();
                        if ($update !== null) {
                            yield $update;
                        }
                        if ($terminal) {
                            break;
                        }
                    }
                    $pubsub->next();
                } catch (Throwable) {
                    // 1-second socket read timeout or disconnect: check DB snapshot and re-subscribe.
                    [$update, $terminal] = $emitIfChanged();
                    if ($update !== null) {
                        yield $update;
                    }
                    if ($terminal || microtime(true) >= $deadline || connection_aborted()) {
                        break;
                    }
                    try {
                        $client->disconnect();
                        $pubsub = $client->pubSubLoop();
                        $pubsub->subscribe($channel);
                    } catch (Throwable) {
                        usleep(250_000);
                    }
                }
            }

            try {
                $pubsub->unsubscribe();
            } catch (Throwable) {
                // Ignore cleanup failure on closed socket.
            }
        } finally {
            try {
                $client->disconnect();
            } catch (Throwable) {
                // Ignore disconnect failure.
            }
        }
    }

    private function enabled(): bool
    {
        if (! config('subtitles.streaming.sse_redis_pubsub', true)) {
            return false;
        }

        if (app()->runningUnitTests() && ! config('subtitles.streaming.force_pubsub_in_tests', false)) {
            return false;
        }

        return config('database.redis.client') === 'predis'
            && filled(config('database.redis.default.host'));
    }

    private function subscriberClient(): ?PredisClient
    {
        try {
            $config = config('database.redis.default', []);
            if (! is_array($config)) {
                return null;
            }

            $url = is_string($config['url'] ?? null) && $config['url'] !== '' ? parse_url($config['url']) : false;
            $host = is_array($url) && isset($url['host']) ? $url['host'] : ($config['host'] ?? null);
            if (blank($host)) {
                return null;
            }

            $scheme = is_array($url) && isset($url['scheme'])
                ? strtolower((string) $url['scheme'])
                : strtolower((string) ($config['scheme'] ?? 'tcp'));
            if ($scheme === 'redis') {
                $scheme = 'tcp';
            } elseif ($scheme === 'rediss') {
                $scheme = 'tls';
            }

            $port = is_array($url) && isset($url['port']) ? (int) $url['port'] : (int) ($config['port'] ?? 6379);
            $username = is_array($url) && isset($url['user']) ? urldecode($url['user']) : ($config['username'] ?? null);
            $password = is_array($url) && isset($url['pass']) ? urldecode($url['pass']) : ($config['password'] ?? null);
            $database = is_array($url) && isset($url['path']) && trim($url['path'], '/') !== ''
                ? (int) trim($url['path'], '/')
                : (int) ($config['database'] ?? 0);

            $prefix = (string) config('database.redis.options.prefix', '');

            return new PredisClient([
                'scheme' => $scheme,
                'host' => $host,
                'port' => $port,
                'database' => $database,
                ...(! blank($username) ? ['username' => $username] : []),
                ...(! blank($password) ? ['password' => $password] : []),
                'timeout' => (float) ($config['timeout'] ?? 2.0),
                'read_write_timeout' => 0.5,
            ], $prefix !== '' ? ['prefix' => $prefix] : []);
        } catch (Throwable) {
            return null;
        }
    }
}
