<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Resources;

use Spatie\LaravelData\Resource;
use Src\Application\Shared\Helpers\DateFormatHelper;
use Src\Domain\Process\Models\ProcessExport;

class AppUserProcessExportResource extends Resource
{
    /**
     * @param  array<string, mixed>|null  $filters
     */
    public function __construct(
        public string $id,
        public string $organization_id,
        public string $status,
        public string $format,
        public ?array $filters,
        public int $row_count,
        public int $action_row_count,
        public ?string $file_name,
        public ?string $error_message,
        public bool $downloadable,
        public ?string $download_url,
        public ?string $started_at,
        public ?string $completed_at,
        public ?string $expires_at,
        public string $created_at,
    ) {}

    public static function fromModel(ProcessExport $export): self
    {
        $downloadable = $export->isDownloadable();
        $format = (($export->filters['format'] ?? null) === 'pdf') ? 'pdf' : 'xlsx';

        return new self(
            id: $export->id,
            organization_id: (string) $export->organization_id,
            status: $export->status->value,
            format: $format,
            filters: $export->filters,
            row_count: $export->row_count,
            action_row_count: (int) ($export->action_row_count ?? 0),
            file_name: $export->file_name,
            error_message: $export->error_message,
            downloadable: $downloadable,
            download_url: $downloadable
                ? route('app-user.processes.exports.download', [
                    'processExport' => $export->id,
                ])
                : null,
            started_at: $export->started_at ? DateFormatHelper::formatDateWithTime($export->started_at) : null,
            completed_at: $export->completed_at ? DateFormatHelper::formatDateWithTime($export->completed_at) : null,
            expires_at: $export->expires_at ? DateFormatHelper::formatDateWithTime($export->expires_at) : null,
            created_at: DateFormatHelper::formatDateWithTime($export->created_at),
        );
    }
}
