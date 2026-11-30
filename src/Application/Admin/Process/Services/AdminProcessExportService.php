<?php

declare(strict_types=1);

namespace Src\Application\Admin\Process\Services;

use Illuminate\Support\Facades\Storage;
use Src\Application\Admin\Process\Data\AdminProcessExportData;
use Src\Application\Admin\Process\Jobs\GenerateAdminProcessExportJob;
use Src\Domain\Process\Enums\ProcessExportStatus;
use Src\Domain\Process\Models\ProcessExport;
use Src\Domain\User\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

readonly class AdminProcessExportService
{
    public function queue(
        AdminProcessExportData $filters,
        ?User $requestedBy = null,
    ): ProcessExport {
        $export = ProcessExport::query()->create([
            'organization_id' => $filters->organization_id,
            'requested_by' => $requestedBy?->id,
            'status' => ProcessExportStatus::Pending,
            'filters' => $filters->toFilterArray(),
            'row_count' => 0,
            'action_row_count' => 0,
        ]);

        dispatch(new GenerateAdminProcessExportJob($export->id));

        return $export->load(['organization', 'requestedByUser']);
    }

    public function rerun(string $sourceExportId, ?User $requestedBy = null): ProcessExport
    {
        $source = $this->find($sourceExportId);
        $filters = AdminProcessExportData::hydrate($source->filters ?? []);

        return $this->queue($filters, $requestedBy);
    }

    public function find(string $exportId): ProcessExport
    {
        $export = ProcessExport::query()
            ->withDetails()
            ->whereKey($exportId)
            ->first();

        if (! $export instanceof ProcessExport) {
            throw new NotFoundHttpException('Export not found.');
        }

        return $export;
    }

    public function download(ProcessExport $export): StreamedResponse
    {
        if (! $export->isDownloadable()) {
            throw new NotFoundHttpException('Export file is not available.');
        }

        $disk = $export->disk ?: (string) config('process-export.disk', 'local');
        $path = (string) $export->file_path;

        if (! Storage::disk($disk)->exists($path)) {
            throw new NotFoundHttpException('Export file is missing.');
        }

        return Storage::disk($disk)->download(
            $path,
            $export->file_name ?: basename($path),
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]
        );
    }
}
