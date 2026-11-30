<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\AppUser\Process\Support\AppUserProcessExportActionQueryService;
use Src\Application\AppUser\Process\Support\AppUserProcessExportQueryService;

/**
 * Workbook orchestrator for AppUser process exports: Procesos sheet always; Actuaciones sheet when requested.
 */
class AppUserProcessWorkbookExport implements WithMultipleSheets
{
    /** @var list<object>|null */
    private ?array $resolvedSheets = null;

    private ?AppUserProcessesExcelExport $processesSheet = null;

    private ?AppUserProcessActionsExcelExport $actionsSheet = null;

    public function __construct(
        private readonly string $organizationId,
        private readonly AppUserProcessExportData $filters,
        private readonly AppUserProcessExportQueryService $processQueryService,
        private readonly AppUserProcessExportActionQueryService $actionQueryService,
    ) {}

    /**
     * @return list<object>
     */
    public function sheets(): array
    {
        if ($this->resolvedSheets !== null) {
            return $this->resolvedSheets;
        }

        $this->processesSheet = new AppUserProcessesExcelExport(
            organizationId: $this->organizationId,
            filters: $this->filters,
            queryService: $this->processQueryService,
        );

        $sheets = [$this->processesSheet];

        if ($this->filters->include_actions) {
            $this->actionsSheet = new AppUserProcessActionsExcelExport(
                organizationId: $this->organizationId,
                filters: $this->filters,
                actionQueryService: $this->actionQueryService,
            );
            $sheets[] = $this->actionsSheet;
        }

        return $this->resolvedSheets = $sheets;
    }

    public function processRowCount(): int
    {
        return $this->processesSheet?->rowCount() ?? 0;
    }

    public function actionRowCount(): int
    {
        return $this->actionsSheet?->rowCount() ?? 0;
    }
}
