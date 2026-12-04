<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\AppUser\Process\Jobs\GenerateAppUserProcessExportJob;
use Src\Application\AppUser\Process\Resources\AppUserProcessExportResource;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Process\Enums\ProcessExportStatus;
use Src\Domain\Process\Models\ProcessExport;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

readonly class AppUserProcessExportService
{
    public function queue(Organization $organization, AppUserProcessExportData $filters, AppUser $requestedBy): ProcessExport
    {
        $export = ProcessExport::query()->create([
            'organization_id' => $organization->id,
            'requested_by' => $requestedBy->id,
            'status' => ProcessExportStatus::Pending,
            'filters' => $filters->toFilterArray(),
            'row_count' => 0,
            'action_row_count' => 0,
            'disk' => (string) config('process-export.disk', 'local'),
        ]);

        GenerateAppUserProcessExportJob::dispatch($export->id);

        return $export;
    }

    /**
     * @return LengthAwarePaginator<int, mixed>
     */
    public function history(Organization $organization, int $perPage = 15, int $page = 1): LengthAwarePaginator
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        return ProcessExport::query()
            ->where('organization_id', $organization->id)
            ->where('filters->scope', 'app_user_processes')
            ->latest('created_at')
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(
                fn (ProcessExport $export): AppUserProcessExportResource => AppUserProcessExportResource::fromModel($export)
            );
    }

    public function find(Organization $organization, string $exportId): ProcessExport
    {
        $export = ProcessExport::query()
            ->where('organization_id', $organization->id)
            ->where('filters->scope', 'app_user_processes')
            ->where('id', $exportId)
            ->first();

        if (! $export instanceof ProcessExport) {
            throw new NotFoundHttpException(__('process.export_not_found'));
        }

        return $export;
    }

    public function rerun(Organization $organization, string $exportId, AppUser $requestedBy): ProcessExport
    {
        $previous = $this->find($organization, $exportId);
        $filters = AppUserProcessExportData::hydrate($previous->filters ?? []);

        return $this->queue($organization, $filters, $requestedBy);
    }

    public function download(Organization $organization, string $exportId): StreamedResponse
    {
        $export = $this->find($organization, $exportId);

        if ($export->status !== ProcessExportStatus::Completed) {
            throw new HttpException(409, __('process.export_not_ready'));
        }

        if ($export->expires_at !== null && $export->expires_at->isPast()) {
            throw new HttpException(410, __('process.export_expired'));
        }

        $disk = Storage::disk($export->disk);
        if (! $export->file_path || ! $disk->exists($export->file_path)) {
            throw new HttpException(410, __('process.export_file_missing'));
        }

        $isPdf = ($export->filters['format'] ?? null) === 'pdf'
            || str_ends_with(strtolower($export->file_path), '.pdf');

        return $disk->download(
            $export->file_path,
            $export->file_name ?: ($isPdf ? 'procesos.pdf' : 'procesos.xlsx'),
            [
                'Content-Type' => $isPdf
                    ? 'application/pdf'
                    : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]
        );
    }
}
