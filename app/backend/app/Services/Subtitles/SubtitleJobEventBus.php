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

        for ($tick = 1; $tick < $maxSeconds && ! connection_aborted(); $tick++) {
            sleep(1);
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
                    // 1-second socket read timeout: verify deadline, abort state, and DB snapshot.
                    [$update, $terminal] = $emitIfChanged();
                    if ($update !== null) {
                        yield $update;
                    }
                    if ($terminal) {
                        break;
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
            if (! is_array($config) || blank($config['host'] ?? null)) {
                return null;
            }
            $prefix = (string) config('database.redis.options.prefix', '');

            return new PredisClient([
                'scheme' => 'tcp',
                'host' => $config['host'],
                'port' => (int) ($config['port'] ?? 6379),
                'database' => (int) ($config['database'] ?? 0),
                ...(! blank($config['username'] ?? null) ? ['username' => $config['username']] : []),
                ...(! blank($config['password'] ?? null) ? ['password' => $config['password']] : []),
                'timeout' => (float) ($config['timeout'] ?? 2.0),
                'read_write_timeout' => 1.0,
            ], $prefix !== '' ? ['prefix' => $prefix] : []);
        } catch (Throwable) {
            return null;
        }
    }
}
