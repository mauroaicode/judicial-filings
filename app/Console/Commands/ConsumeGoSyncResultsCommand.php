<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Src\Application\Shared\Services\Process\GoSync\GoSyncHmacSigner;
use Src\Application\Shared\Services\Process\GoSync\GoSyncResultIngester;
use Src\Application\Shared\Services\Process\GoSync\GoSyncStreamDispatcher;
use Throwable;

/**
 * Lightweight Redis Streams consumer daemon for results produced by the Go Sync Engine.
 * Run under Laravel Forge Supervisor (1 process, ~40 MB RAM) alongside the Go Engine.
 */
class ConsumeGoSyncResultsCommand extends Command
{
    protected $signature = 'judicial:consume-go-sync-results
                            {--once : Drain currently available messages and exit (ideal for tests/cron)}
                            {--max-messages=0 : Stop after processing N messages (0 = unlimited)}
                            {--block-ms=2000 : XREADGROUP block timeout in milliseconds}
                            {--consumer= : Optional consumer name override}';

    protected $description = 'Consume sync results emitted by the Go Sync Engine from Redis Streams';

    private bool $shouldStop = false;

    public function handle(
        GoSyncStreamDispatcher $dispatcher,
        GoSyncHmacSigner $signer,
        GoSyncResultIngester $ingester,
    ): int {
        $stream = $dispatcher->resultsStream();
        $group = (string) config('judicial-sync.go_engine.consumer_group', 'laravel-results-consumers');
        $consumer = (string) ($this->option('consumer') ?: (gethostname().'-'.getmypid()));
        $connection = $dispatcher->redisConnection();
        $once = (bool) $this->option('once');
        $maxMessages = max(0, (int) $this->option('max-messages'));
        $blockMs = max(100, (int) $this->option('block-ms'));
        $channel = config('judicial-sync.log_channel', 'judicial_sync_notifications');

        $this->registerSignalHandlers();

        $redis = Redis::connection($connection);
        $this->ensureConsumerGroup($redis, $stream, $group);

        $this->info("Consuming Go Sync Engine results from stream [{$stream}] (group: {$group}, consumer: {$consumer})");

        $processed = 0;

        while (! $this->shouldStop) {
            if ($maxMessages > 0 && $processed >= $maxMessages) {
                break;
            }

            $readCount = $maxMessages > 0 ? min(50, $maxMessages - $processed) : 50;
            $args = ['GROUP', $group, $consumer, 'COUNT', (string) $readCount];
            if (! $once) {
                $args[] = 'BLOCK';
                $args[] = (string) $blockMs;
            }
            $args[] = 'STREAMS';
            $args[] = $stream;
            $args[] = '>';

            $raw = GoSyncStreamDispatcher::rawCommand($redis, 'XREADGROUP', $args);
            $messages = $this->extractMessages($raw);

            if ($messages === []) {
                if ($once) {
                    break;
                }

                continue;
            }

            foreach ($messages as $msgId => $fields) {
                $payloadStr = (string) ($fields['payload'] ?? '');
                $signature = isset($fields['signature']) ? (string) $fields['signature'] : null;

                if ($payloadStr === '' || ! $signer->verify($payloadStr, $signature)) {
                    Log::channel($channel)->warning('ConsumeGoSyncResultsCommand: rejected invalid/unsigned message', [
                        'stream' => $stream,
                        'msg_id' => $msgId,
                    ]);
                    GoSyncStreamDispatcher::rawCommand($redis, 'XACK', [$stream, $group, $msgId]);

                    continue;
                }

                try {
                    $decoded = json_decode($payloadStr, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $this->ingestWithRetry($ingester, $decoded, $channel, $msgId);
                    }
                    GoSyncStreamDispatcher::rawCommand($redis, 'XACK', [$stream, $group, $msgId]);
                    $processed++;
                } catch (Throwable $e) {
                    Log::channel($channel)->error('ConsumeGoSyncResultsCommand: failed to ingest Go sync result', [
                        'stream' => $stream,
                        'msg_id' => $msgId,
                        'error' => $e->getMessage(),
                    ]);
                    // Leave unacked so operator / XAUTOCLAIM can inspect and retry.
                }

                if ($maxMessages > 0 && $processed >= $maxMessages) {
                    break;
                }
            }
        }

        $this->info("Processed {$processed} Go Sync Engine result message(s).");

        return self::SUCCESS;
    }

    /**
     * Retries transient DB lock/deadlock errors up to 3 times before giving up on a result message.
     *
     * @param  array<string, mixed>  $decoded
     */
    private function ingestWithRetry(GoSyncResultIngester $ingester, array $decoded, string $channel, string $msgId): void
    {
        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $ingester->handle($decoded);

                return;
            } catch (Throwable $e) {
                $msg = strtolower($e->getMessage());
                $isTransient = str_contains($msg, 'deadlock')
                    || str_contains($msg, 'lock wait timeout')
                    || str_contains($msg, 'gone away');

                if (! $isTransient || $attempt >= $maxAttempts) {
                    throw $e;
                }

                Log::channel($channel)->warning('ConsumeGoSyncResultsCommand: transient DB lock error, retrying', [
                    'msg_id' => $msgId,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);
                usleep(250_000 * $attempt);
            }
        }
    }

    private function ensureConsumerGroup(mixed $redis, string $stream, string $group): void
    {
        try {
            $res = GoSyncStreamDispatcher::rawCommand($redis, 'XGROUP', ['CREATE', $stream, $group, '0', 'MKSTREAM']);
            if ($res === false && method_exists($redis->client(), 'getLastError')) {
                $err = (string) $redis->client()->getLastError();
                if ($err !== '' && ! str_contains($err, 'BUSYGROUP')) {
                    throw new \RuntimeException($err);
                }
            }
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'BUSYGROUP')) {
                throw $e;
            }
        }
    }

    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void {
            $this->shouldStop = true;
        });
        pcntl_signal(SIGINT, function (): void {
            $this->shouldStop = true;
        });
    }

    /**
     * Normalizes XREADGROUP responses across phpredis and predis.
     *
     * @return array<string, array<string, string>>
     */
    private function extractMessages(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $out = [];

        // phpredis associative format: [streamName => [msgId => [field => val]]]
        if (! array_is_list($raw)) {
            foreach ($raw as $entries) {
                if (! is_array($entries)) {
                    continue;
                }
                foreach ($entries as $msgId => $fields) {
                    if (is_array($fields)) {
                        $out[(string) $msgId] = $this->normalizeFields($fields);
                    }
                }
            }

            return $out;
        }

        // Standard Redis RESP list format: [[streamName, [[msgId, [k, v, ...]], ...]]]
        foreach ($raw as $streamEntry) {
            if (! is_array($streamEntry) || ! isset($streamEntry[1]) || ! is_array($streamEntry[1])) {
                continue;
            }
            foreach ($streamEntry[1] as $msgEntry) {
                if (! is_array($msgEntry) || ! isset($msgEntry[0], $msgEntry[1]) || ! is_array($msgEntry[1])) {
                    continue;
                }
                $out[(string) $msgEntry[0]] = $this->normalizeFields($msgEntry[1]);
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $fields
     * @return array<string, string>
     */
    private function normalizeFields(array $fields): array
    {
        if (! array_is_list($fields)) {
            $out = [];
            foreach ($fields as $k => $v) {
                $out[(string) $k] = (string) $v;
            }

            return $out;
        }

        $out = [];
        $count = count($fields);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $out[(string) $fields[$i]] = (string) $fields[$i + 1];
        }

        return $out;
    }
}
