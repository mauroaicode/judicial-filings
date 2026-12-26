<?php

declare(strict_types=1);

namespace Src\Application\Shared\Services\Process\GoSync;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Src\Application\Shared\Helpers\ProcessPhantomInstanceHelper;
use Src\Domain\JudicialSync\Models\JudicialSyncRun;
use Src\Domain\Process\Enums\ProcessDataSourceSlug;
use Src\Domain\Process\Models\Process;

/**
 * Publishes daily sync requests to the Go Sync Engine Redis Stream (`notijudicial:sync:requests`).
 * Builds per-radicado KnownInstances in 2 bulk SQL queries (no N+1 across 14,000+ radicados).
 */
final readonly class GoSyncStreamDispatcher
{
    public const SCHEMA_VERSION = 1;

    public function __construct(
        private GoSyncHmacSigner $signer,
    ) {}

    /**
     * @param  list<string>  $processNumbers
     * @return array{dispatched: int, run_key: string, stream: string}
     */
    public function dispatch(
        JudicialSyncRun $run,
        array $processNumbers,
        ?string $organizationId = null,
        string $priority = 'default',
        bool $notify = true,
    ): array {
        $tenantId = $this->tenantId();
        $stream = $this->requestsStream();
        $runKey = self::runProgressKey($tenantId, $run->id);
        $total = count($processNumbers);

        if ($total === 0) {
            return ['dispatched' => 0, 'run_key' => $runKey, 'stream' => $stream];
        }

        $knownByRadicado = $this->loadKnownInstancesByRadicado($processNumbers);
        $skipInactiveDays = (int) config('judicial-sync.inactive_skip_threshold_days', 2);
        $skipSnapshotCache = (bool) config('judicial-sync.go_engine.skip_snapshot_cache', false);
        $maxLen = max(1000, (int) config('judicial-sync.go_engine.stream_maxlen', 100000));
        $connection = $this->redisConnection();

        $redis = Redis::connection($connection);

        // Initialize atomic run progress hash before publishing messages so live status is immediately available.
        self::rawCommand($redis, 'HSET', [
            $runKey,
            'total', (string) $total,
            'processed', '0',
            'changed', '0',
            'unchanged', '0',
            'not_found', '0',
            'failed', '0',
            'cache_hits', '0',
            'dedup_shared', '0',
            'tenant_id', $tenantId,
            'run_id', $run->id,
            'organization_id', $organizationId ?? '',
            'started_at', now()->toIso8601String(),
        ]);
        self::rawCommand($redis, 'EXPIRE', [$runKey, (string) (48 * 3600)]);

        $nowIso = now()->toIso8601String();
        $dispatched = 0;
        $radicadosSetKey = $runKey.':radicados';

        foreach (array_chunk($processNumbers, 500) as $chunk) {
            self::rawCommand($redis, 'SADD', [$radicadosSetKey, ...$chunk]);

            foreach ($chunk as $radicado) {
                $jobId = (string) Str::ulid();
                $payloadArray = [
                    'schema_version' => self::SCHEMA_VERSION,
                    'job_id' => $jobId,
                    'idempotency_key' => "{$tenantId}:{$run->id}:{$radicado}",
                    'tenant_id' => $tenantId,
                    'run_id' => $run->id,
                    'organization_id' => $organizationId ?? '',
                    'source' => 'judicial_branch',
                    'priority' => $priority,
                    'process_number' => $radicado,
                    'known_instances' => $knownByRadicado[$radicado] ?? [],
                    'skip_inactive_days' => $skipInactiveDays,
                    'check_replication' => $this->shouldCheckReplication($radicado),
                    'notify' => $notify,
                    'total_in_run' => $total,
                    'requested_at' => $nowIso,
                    'skip_snapshot_cache' => $skipSnapshotCache,
                ];

                $json = json_encode($payloadArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $signature = $this->signer->sign($json);

                $args = [$stream, 'MAXLEN', '~', (string) $maxLen, '*', 'payload', $json];
                if ($signature !== '') {
                    $args[] = 'signature';
                    $args[] = $signature;
                }

                self::rawCommand($redis, 'XADD', $args);
                $dispatched++;
            }
        }

        self::rawCommand($redis, 'EXPIRE', [$radicadosSetKey, (string) (48 * 3600)]);

        Log::channel(config('judicial-sync.log_channel', 'judicial_sync_notifications'))
            ->info('GoSyncStreamDispatcher: published sync requests to Go Engine', [
                'run_id' => $run->id,
                'tenant_id' => $tenantId,
                'organization_id' => $organizationId,
                'stream' => $stream,
                'dispatched' => $dispatched,
            ]);

        return [
            'dispatched' => $dispatched,
            'run_key' => $runKey,
            'stream' => $stream,
        ];
    }

    /**
     * Reads live pending/failed counts from the Go Engine Redis hash for a `go:` run.
     *
     * @return array{total: int, processed: int, pending: int, failed: int}|null
     */
    public function readRunProgress(string $runId): ?array
    {
        try {
            $raw = self::rawCommand(
                Redis::connection($this->redisConnection()),
                'HGETALL',
                [self::runProgressKey($this->tenantId(), $runId)],
            );

            if (! is_array($raw) || $raw === []) {
                return null;
            }

            $map = $this->normalizeHashMap($raw);
            $total = (int) ($map['total'] ?? 0);
            $processed = (int) ($map['processed'] ?? 0);
            $failed = (int) ($map['failed'] ?? 0);

            return [
                'total' => $total,
                'processed' => $processed,
                'pending' => max(0, $total - $processed),
                'failed' => $failed,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns all radicados from this run that succeeded (neither failed nor not_found)
     * so Laravel can bulk-refresh `last_api_update` for unchanged processes in O(chunks) SQL queries.
     *
     * @return list<string>
     */
    public function pullSucceededRadicadosForRun(string $runId): array
    {
        try {
            $redis = Redis::connection($this->redisConnection());
            $runKey = self::runProgressKey($this->tenantId(), $runId);
            $radicadosKey = $runKey.':radicados';
            $excludedKey = $runKey.':excluded';

            $diff = self::rawCommand($redis, 'SDIFF', [$radicadosKey, $excludedKey]);
            self::rawCommand($redis, 'DEL', [$radicadosKey, $excludedKey]);

            if (! is_array($diff)) {
                return [];
            }

            return array_values(array_filter(array_map(static fn (mixed $v): string => (string) $v, $diff)));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Executes raw Redis CLI commands consistently across phpredis (`rawCommand`) and predis (`executeRaw`).
     *
     * @param  list<string>  $args
     */
    public static function rawCommand(mixed $connection, string $command, array $args): mixed
    {
        $client = $connection->client();

        if (method_exists($client, 'rawCommand')) {
            return $client->rawCommand($command, ...$args);
        }

        return $client->executeRaw([$command, ...$args]);
    }

    public function tenantId(): string
    {
        return (string) config('judicial-sync.go_engine.tenant_id', 'notijudicial-core');
    }

    public function requestsStream(): string
    {
        return (string) config('judicial-sync.go_engine.requests_stream', 'notijudicial:sync:requests');
    }

    public function resultsStream(): string
    {
        $prefix = (string) config('judicial-sync.go_engine.results_stream_prefix', 'notijudicial:sync:results');

        return "{$prefix}:{$this->tenantId()}";
    }

    public function redisConnection(): string
    {
        return (string) config('judicial-sync.go_engine.redis_connection', 'sync_engine');
    }

    public static function runProgressKey(string $tenantId, string $runId): string
    {
        return "notijudicial:sync:run:{$tenantId}:{$runId}";
    }

    /**
     * Fetches existing Judicial Branch instances + max action stats + subject flags in bulk queries.
     *
     * @param  list<string>  $processNumbers
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadKnownInstancesByRadicado(array $processNumbers): array
    {
        /** @var array<string, list<array<string, mixed>>> $grouped */
        $grouped = [];

        foreach (array_chunk($processNumbers, 1000) as $chunk) {
            $processes = Process::query()
                ->whereIn('process_number', $chunk)
                ->where('is_manual_sync', false)
                ->whereNotNull('process_id')
                ->whereHas('processDataSource', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->where('slug', ProcessDataSourceSlug::JudicialBranch->value))
                ->get([
                    'id',
                    'process_id',
                    'process_number',
                    'court',
                    'speaker',
                    'department',
                    'litigants',
                    'is_private',
                    'process_date',
                    'last_activity_date',
                    'last_api_update',
                ]);

            if ($processes->isEmpty()) {
                continue;
            }

            $processIds = $processes->pluck('id')->all();

            $actionStats = DB::table('process_actions')
                ->whereIn('process_id', $processIds)
                ->groupBy('process_id')
                ->selectRaw('process_id, MAX(action_registration_id) as max_reg_id, MAX(action_date) as max_action_date, COUNT(*) as actions_count')
                ->get()
                ->keyBy('process_id');

            $subjectIds = DB::table('process_process_subject')
                ->whereIn('process_id', $processIds)
                ->distinct()
                ->pluck('process_id')
                ->flip()
                ->all();

            $byRadicado = $processes->groupBy('process_number');
            $skipPhantoms = (bool) config('judicial-sync.skip_phantom_instance_actuaciones', true);

            /** @var array<string, string> $sameCourtMaxActionDate */
            $sameCourtMaxActionDate = [];
            foreach ($processes as $process) {
                $stat = $actionStats->get($process->id);
                if ($stat !== null && $stat->max_action_date !== null) {
                    $d = Date::parse((string) $stat->max_action_date)->format('Y-m-d');
                    $courtKey = $process->process_number.'|'.mb_strtolower(trim((string) ($process->court ?? '')));
                    if (! isset($sameCourtMaxActionDate[$courtKey]) || $d > $sameCourtMaxActionDate[$courtKey]) {
                        $sameCourtMaxActionDate[$courtKey] = $d;
                    }
                }
            }

            foreach ($processes as $process) {
                $stat = $actionStats->get($process->id);
                $maxRegId = $stat !== null ? (int) ($stat->max_reg_id ?? 0) : 0;
                $maxActionDate = $stat !== null && $stat->max_action_date !== null
                    ? Date::parse((string) $stat->max_action_date)->format('Y-m-d')
                    : '';
                $hasActions = $stat !== null && (int) ($stat->actions_count ?? 0) > 0;
                $hasSubjects = array_key_exists($process->id, $subjectIds);
                $hasMeaningfulLit = ProcessPhantomInstanceHelper::hasMeaningfulLitigants($process->litigants);

                $isPhantom = false;
                if ($skipPhantoms && ! $hasActions && ! $hasSubjects && ! $hasMeaningfulLit) {
                    $siblings = $byRadicado->get($process->process_number);
                    if ($siblings !== null && $siblings->count() > 1) {
                        $pDate = $process->process_date->format('Y-m-d');
                        $isPhantom = $siblings->contains(function (Process $other) use ($process, $pDate, $subjectIds): bool {
                            if ($other->id === $process->id) {
                                return false;
                            }

                            if ($other->court !== $process->court || $other->department !== $process->department || $other->process_date->format('Y-m-d') !== $pDate) {
                                return false;
                            }

                            return array_key_exists($other->id, $subjectIds)
                                || ProcessPhantomInstanceHelper::hasMeaningfulLitigants($other->litigants);
                        });
                    }
                }

                $pn = (string) $process->process_number;
                $courtKey = $pn.'|'.mb_strtolower(trim((string) ($process->court ?? '')));

                $grouped[$pn][] = [
                    'judicial_id' => (int) $process->process_id,
                    'court' => (string) ($process->court ?? ''),
                    'speaker' => (string) ($process->speaker ?? ''),
                    'department' => (string) ($process->department ?? ''),
                    'is_private' => (bool) $process->is_private,
                    'last_activity_date' => $process->last_activity_date?->format('Y-m-d') ?? '',
                    'last_api_update' => $process->last_api_update?->toIso8601String() ?? '',
                    'max_action_reg_id' => $maxRegId,
                    'max_action_date' => $maxActionDate,
                    'has_actions' => $hasActions,
                    'has_subjects' => $hasSubjects,
                    'has_meaningful_litigants' => $hasMeaningfulLit,
                    'is_phantom' => $isPhantom,
                    'sibling_max_action_date' => $hasActions ? ('') : $sameCourtMaxActionDate[$courtKey] ?? '',
                ];
            }
        }

        return $grouped;
    }

    private function shouldCheckReplication(string $processNumber): bool
    {
        if (! (bool) config('judicial-sync.replication_staleness.enabled', true)) {
            return false;
        }

        if (! (bool) config('judicial-sync.replication_staleness.split_runs', true)) {
            return true;
        }

        $afternoonHour = (int) config('judicial-sync.replication_staleness.afternoon_starts_at_hour', 12);
        $slot = Date::now()->hour >= $afternoonHour ? 1 : 0;

        return (crc32($processNumber) % 2) === $slot;
    }

    /**
     * phpredis returns associative arrays for HGETALL while rawCommand/predis may return flat lists.
     *
     * @param  array<mixed>  $raw
     * @return array<string, string>
     */
    private function normalizeHashMap(array $raw): array
    {
        if (! array_is_list($raw)) {
            $out = [];
            foreach ($raw as $k => $v) {
                $out[(string) $k] = (string) $v;
            }

            return $out;
        }

        $out = [];
        $count = count($raw);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $out[(string) $raw[$i]] = (string) $raw[$i + 1];
        }

        return $out;
    }
}
