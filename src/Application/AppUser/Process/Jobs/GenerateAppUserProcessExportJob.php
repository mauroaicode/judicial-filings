<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\AppUser\Process\Exports\AppUserProcessWorkbookExport;
use Src\Application\AppUser\Process\Pdf\GenerateAppUserProcessesListPdfService;
use Src\Application\AppUser\Process\Services\NotifyAppUserProcessExportFinishedService;
use Src\Application\AppUser\Process\Support\AppUserProcessExportActionQueryService;
use Src\Application\AppUser\Process\Support\AppUserProcessExportQueryService;
use Src\Domain\JudicialSync\Models\JudicialSyncRun;
use Src\Domain\Process\Enums\ProcessExportStatus;
use Src\Domain\Process\Models\ProcessExport;
use Throwable;

class GenerateAppUserProcessExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public int $timeout;

    public int $maxExceptions = 3;

    public function __construct(
        public readonly string $processExportId,
        public readonly int $syncDeferCount = 0,
    ) {
        $this->onQueue((string) config('process-export.app_user_queue', 'exports-app-user'));
        $this->tries = (int) config('process-export.tries', 5);
        $this->timeout = (int) config('process-export.timeout', 300);
    }

    public function handle(
        AppUserProcessExportQueryService $queryService,
        AppUserProcessExportActionQueryService $actionQueryService,
        NotifyAppUserProcessExportFinishedService $notifier,
        ?GenerateAppUserProcessesListPdfService $pdfService = null,
    ): void {
        $export = ProcessExport::query()->with('organization')->find($this->processExportId);
        if (! $export instanceof ProcessExport || $export->organization_id === null) {
            return;
        }

        if (in_array($export->status, [ProcessExportStatus::Completed, ProcessExportStatus::Failed], true)) {
            return;
        }

        if ($this->shouldDeferForActiveSync()) {
            $maxReleases = (int) config('process-export.sync_defer_max_releases', 60);
            if ($this->syncDeferCount < $maxReleases) {
                $delay = max(10, (int) config('process-export.sync_defer_seconds', 60));

                Log::info('GenerateAppUserProcessExportJob deferred while daily judicial sync is active', [
                    'export_id' => $export->id,
                    'organization_id' => $export->organization_id,
                    'defer_count' => $this->syncDeferCount + 1,
                    'delay_seconds' => $delay,
                ]);

                dispatch(new self($export->id, $this->syncDeferCount + 1))
                    ->delay(now()->addSeconds($delay));

                return;
            }
        }

        $lockSeconds = max(60, (int) config('process-export.org_lock_seconds', 600));
        $lock = Cache::lock('process-export:app-user:'.$export->organization_id, $lockSeconds);

        if (! $lock->get()) {
            $this->release(30);

            return;
        }

        try {
            $export->forceFill([
                'status' => ProcessExportStatus::Processing,
                'started_at' => now(),
                'error_message' => null,
            ])->save();

            $filters = AppUserProcessExportData::hydrate($export->filters ?? []);

            if ($filters->include_actions) {
                $maxActions = (int) config('process-export.max_action_rows', 100000);
                $actionCount = $actionQueryService->countRows($export->organization_id, $filters);
                if ($maxActions > 0 && $actionCount > $maxActions) {
                    $export->forceFill([
                        'status' => ProcessExportStatus::Failed,
                        'action_row_count' => $actionCount,
                        'error_message' => __('process.export_actions_limit_exceeded', [
                            'count' => number_format($actionCount),
                            'max' => number_format($maxActions),
                        ]),
                        'completed_at' => now(),
                    ])->save();

                    $notifier->handle($export->fresh());

                    return;
                }
            }

            $disk = (string) config('process-export.disk', 'local');
            $directory = trim((string) config('process-export.directory', 'exports/processes'), '/');
            $slug = Str::slug($export->organization?->name ?: 'organizacion');
            $timestamp = now()->format('Ymd-His');

            if ($filters->isPdf()) {
                $maxPdfRows = (int) config('process-export.max_pdf_rows', 2000);
                $processCount = $queryService->countRows($export->organization_id, $filters);

                if ($maxPdfRows > 0 && $processCount > $maxPdfRows) {
                    $export->forceFill([
                        'status' => ProcessExportStatus::Failed,
                        'row_count' => $processCount,
                        'error_message' => __('process.export_pdf_limit_exceeded', [
                            'count' => number_format($processCount),
                            'max' => number_format($maxPdfRows),
                        ]),
                        'completed_at' => now(),
                    ])->save();

                    $notifier->handle($export->fresh());

                    return;
                }

                $fileName = sprintf('procesos-%s-%s.pdf', $slug, $timestamp);
                $filePath = sprintf('%s/app-user/%s/%s.pdf', $directory, $export->organization_id, $export->id);

                Storage::disk($disk)->makeDirectory(dirname($filePath));

                $pdfGenerator = $pdfService ?? resolve(GenerateAppUserProcessesListPdfService::class);
                $rowCount = $pdfGenerator->store($export->organization, $filters, $disk, $filePath);
                $actionRowCount = 0;
            } else {
                $fileName = sprintf('procesos-%s-%s.xlsx', $slug, $timestamp);
                $filePath = sprintf('%s/app-user/%s/%s.xlsx', $directory, $export->organization_id, $export->id);

                Storage::disk($disk)->makeDirectory(dirname($filePath));

                $workbook = new AppUserProcessWorkbookExport(
                    organizationId: $export->organization_id,
                    filters: $filters,
                    processQueryService: $queryService,
                    actionQueryService: $actionQueryService,
                );

                Excel::store($workbook, $filePath, $disk, \Maatwebsite\Excel\Excel::XLSX);

                $rowCount = $workbook->processRowCount();
                $actionRowCount = $workbook->actionRowCount();
            }

            $ttlHours = max(1, (int) config('process-export.ttl_hours', 24));

            $export->forceFill([
                'status' => ProcessExportStatus::Completed,
                'row_count' => $rowCount,
                'action_row_count' => $actionRowCount,
                'disk' => $disk,
                'file_path' => $filePath,
                'file_name' => $fileName,
                'completed_at' => now(),
                'expires_at' => now()->addHours($ttlHours),
            ])->save();

            $notifier->handle($export->fresh());
        } catch (Throwable $e) {
            Log::error('GenerateAppUserProcessExportJob failed', [
                'export_id' => $export->id,
                'organization_id' => $export->organization_id,
                'error' => $e->getMessage(),
            ]);

            $export->forceFill([
                'status' => ProcessExportStatus::Failed,
                'error_message' => Str::limit($e->getMessage(), 1000),
                'completed_at' => now(),
            ])->save();

            $notifier->handle($export->fresh());

            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $export = ProcessExport::query()->find($this->processExportId);
        if (! $export instanceof ProcessExport || in_array($export->status, [ProcessExportStatus::Completed, ProcessExportStatus::Failed], true)) {
            return;
        }

        $export->forceFill([
            'status' => ProcessExportStatus::Failed,
            'error_message' => Str::limit($exception?->getMessage() ?? 'Export failed', 1000),
            'completed_at' => now(),
        ])->save();

        resolve(NotifyAppUserProcessExportFinishedService::class)->handle($export->fresh());
    }

    private function shouldDeferForActiveSync(): bool
    {
        if (! config('process-export.app_user_defer_while_sync_active', false)) {
            return false;
        }

        return JudicialSyncRun::hasActiveBatch();
    }
}
