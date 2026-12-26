<?php

declare(strict_types=1);

namespace Src\Application\Shared\Services\Process\GoSync;

use Illuminate\Support\Facades\Log;
use Src\Application\Shared\Services\Notification\DispatchOrganizationSyncDigest;
use Src\Application\Shared\Services\Process\JudicialSyncLiveStatusBroadcaster;
use Src\Application\Shared\Services\Process\ProcessSyncService;
use Src\Domain\JudicialSync\Enums\JudicialSyncRunStatus;
use Src\Domain\JudicialSync\Models\JudicialSyncRun;
use Src\Domain\Process\Enums\ProcessDataSourceSlug;
use Src\Domain\Process\Models\Process;

/**
 * Ingests results emitted by the Go Sync Engine on `notijudicial:sync:results:{tenant_id}`.
 * Delegates all business rules (double instance, CONSULTA/APELACIÓN alerts, semaphore,
 * privacy transition, digests and Reverb live status) to Laravel's existing services.
 */
final readonly class GoSyncResultIngester
{
    public function __construct(
        private ProcessSyncService $processSyncService,
        private GoSyncStreamDispatcher $dispatcher,
        private JudicialSyncLiveStatusBroadcaster $broadcaster,
    ) {}

    /**
     * @param  array<string, mixed>  $result
     */
    public function handle(array $result): void
    {
        $channel = config('judicial-sync.log_channel', 'judicial_sync_notifications');
        $status = (string) ($result['status'] ?? '');
        $runId = (string) ($result['run_id'] ?? '');
        $processNumber = (string) ($result['process_number'] ?? '');

        if ($status === 'run_completed') {
            $this->handleRunCompleted($runId, $result, $channel);

            return;
        }

        if ($status === 'run_progress') {
            $this->broadcastProgressForRun($runId);

            return;
        }

        if ($status === 'changed' && $processNumber !== '') {
            $processes = is_array($result['processes'] ?? null) ? $result['processes'] : [];
            $instances = is_array($result['instances'] ?? null) ? $result['instances'] : [];
            $notify = (bool) ($result['notify'] ?? true);

            $this->processSyncService->ingestGoSnapshot(
                processNumber: $processNumber,
                apiProcesos: $processes,
                instanceBundles: $instances,
                notify: $notify,
            );
        } elseif ($status === 'failed') {
            Log::channel($channel)->warning('GoSyncResultIngester: radicado sync failed in Go Engine', [
                'run_id' => $runId,
                'process_number' => $processNumber,
                'error_class' => $result['error_class'] ?? null,
                'error_message' => $result['error_message'] ?? null,
            ]);
        } elseif ($status === 'not_found') {
            Log::channel($channel)->info('GoSyncResultIngester: radicado not found in Judicial API', [
                'run_id' => $runId,
                'process_number' => $processNumber,
            ]);
        }

        $this->broadcastProgressForRun($runId);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function handleRunCompleted(string $runId, array $result, string $channel): void
    {
        $run = JudicialSyncRun::query()->find($runId);
        if (! $run instanceof JudicialSyncRun) {
            Log::channel($channel)->warning('GoSyncResultIngester: run_completed for unknown run_id', [
                'run_id' => $runId,
            ]);

            return;
        }

        // Idempotency guard: if already finalized, do not re-dispatch digests.
        if (in_array($run->status, [
            JudicialSyncRunStatus::BatchCompleted,
            JudicialSyncRunStatus::BatchCompletedWithFailures,
            JudicialSyncRunStatus::BatchCancelled,
        ], true)) {
            return;
        }

        $summary = is_array($result['run_summary'] ?? null) ? $result['run_summary'] : [];
        $failedCount = (int) ($summary['failed'] ?? 0);

        // Bulk-refresh last_api_update for unchanged/succeeded radicados so inactive_skip_threshold_days
        // maintains 100% parity with Horizon without writing 12,000 individual rows during the stream.
        $this->refreshLastApiUpdateForRun($runId);

        // Dispatch consolidated digests using the exact same policy as Horizon batches.
        $organizationId = $run->organization_id;
        if ($organizationId !== null && $organizationId !== '') {
            resolve(DispatchOrganizationSyncDigest::class)->handle($organizationId);
        } elseif (config('judicial-sync.auto_digest_after_sync', true)) {
            dispatch_sync(new \Src\Application\Shared\Jobs\DispatchOrganizationDigestsJob);
        }

        $run->completeGoEngineRun($failedCount, $summary);

        Log::channel($channel)->info('GoSyncResultIngester: Go Engine sync run completed', [
            'run_id' => $run->id,
            'organization_id' => $organizationId,
            'summary' => $summary,
            'auto_digest' => config('judicial-sync.auto_digest_after_sync', true),
        ]);
    }

    private function refreshLastApiUpdateForRun(string $runId): void
    {
        $radicados = $this->dispatcher->pullSucceededRadicadosForRun($runId);
        if ($radicados === []) {
            return;
        }

        $now = now();
        foreach (array_chunk($radicados, 1000) as $chunk) {
            Process::query()
                ->whereIn('process_number', $chunk)
                ->where('is_manual_sync', false)
                ->whereNotNull('process_id')
                ->whereHas('processDataSource', fn (\Illuminate\Contracts\Database\Query\Builder $q) => $q->where('slug', ProcessDataSourceSlug::JudicialBranch->value))
                ->update(['last_api_update' => $now]);
        }
    }

    private function broadcastProgressForRun(string $runId): void
    {
        if ($runId === '') {
            return;
        }

        $run = JudicialSyncRun::query()->find($runId);
        if (! $run instanceof JudicialSyncRun) {
            return;
        }

        $progress = $this->dispatcher->readRunProgress($runId);
        if ($progress === null) {
            return;
        }

        $run->setAttribute('queue_pending_jobs', $progress['pending']);
        $run->setAttribute('failed_jobs_count', $progress['failed']);

        $this->broadcaster->broadcast($run, null, force: false);
    }
}
