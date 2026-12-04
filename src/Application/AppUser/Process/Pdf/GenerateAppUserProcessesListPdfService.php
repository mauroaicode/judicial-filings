<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Pdf;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\AppUser\Process\Support\AppUserProcessExportQueryService;
use Src\Application\Shared\Helpers\DateFormatHelper;
use Src\Application\Shared\Pdf\PdfLogoDataUri;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;

readonly class GenerateAppUserProcessesListPdfService
{
    public function __construct(
        private AppUserProcessExportQueryService $queryService,
    ) {}

    public function store(
        Organization $organization,
        AppUserProcessExportData $filters,
        string $disk,
        string $filePath,
    ): int {
        $rows = [];
        $summary = [
            'total' => 0,
            'red' => 0,
            'yellow' => 0,
            'green' => 0,
            'paused' => 0,
            'inactive' => 0,
            'none' => 0,
        ];

        foreach ($this->queryService->yieldPdfRows($organization->id, $filters) as $row) {
            $rows[] = $row;
            $summary['total']++;

            $key = (string) ($row['semaphore_key'] ?? 'none');
            if (array_key_exists($key, $summary)) {
                $summary[$key]++;
            } else {
                $summary['none']++;
            }
        }

        $viewData = [
            'logoDataUri' => PdfLogoDataUri::resolve(),
            'organizationName' => $organization->name,
            'generatedAt' => DateFormatHelper::formatDateWithTime(now()),
            'rows' => $rows,
            'summary' => $summary,
            'appliedFilters' => $this->buildAppliedFilters($filters),
            'includePlaintiffs' => $filters->include_plaintiffs,
            'includeDefendants' => $filters->include_defendants,
            'includeOtherSubjects' => $filters->include_other_subjects,
        ];

        $pdfOutput = Pdf::loadView('pdfs.app-user-processes-list', $viewData)
            ->setPaper('letter', 'landscape')
            ->output();

        Storage::disk($disk)->put($filePath, $pdfOutput);

        return $summary['total'];
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function buildAppliedFilters(AppUserProcessExportData $filters): array
    {
        $items = [];

        $add = static function (string $label, ?string $value) use (&$items): void {
            if ($value !== null && trim($value) !== '') {
                $items[] = ['label' => $label, 'value' => trim($value)];
            }
        };

        $add(__('process.processes_list_pdf_col_radicado'), $filters->process_number);
        $add(__('process.processes_list_pdf_col_court'), $filters->court);
        $add(__('process.processes_list_pdf_col_class'), $filters->process_class);
        $add(__('process.processes_list_pdf_col_plaintiff'), $filters->plaintiff);
        $add(__('process.processes_list_pdf_col_defendant'), $filters->defendant);
        $add(__('process.processes_list_pdf_col_other_subjects'), $filters->other_subjects);

        if ($filters->status !== null) {
            $statusEnum = OrganizationProcessStatus::tryFrom($filters->status);
            $add(__('process.processes_list_pdf_col_status'), $statusEnum?->getLabel() ?? $filters->status);
        }

        if ($filters->severity_color !== null) {
            $add(__('process.processes_list_pdf_col_semaphore'), $this->formatSeverityFilter($filters->severity_color));
        }

        if ($filters->lawyer_role !== null) {
            $roleLabel = match ($filters->lawyer_role) {
                'plaintiff' => __('enums.process_lawyer_role.plaintiff'),
                'defendant' => __('enums.process_lawyer_role.defendant'),
                'none' => 'Sin rol',
                default => $filters->lawyer_role,
            };
            $add(__('process.processes_list_pdf_col_role'), $roleLabel);
        }

        if ($filters->privacy !== null) {
            $add('Privacidad', $filters->privacy === 'private' ? 'Privado' : 'Público');
        }

        $this->addDateFilter($items, 'Fecha registro', $filters->created_at, $filters->created_at_from, $filters->created_at_to);
        $this->addDateFilter($items, 'Fecha radicación', $filters->process_date, $filters->process_date_from, $filters->process_date_to);
        $this->addDateFilter($items, 'Última sincronización', null, $filters->last_api_update_from, $filters->last_api_update_to);

        if ($this->isTruthyFlag($filters->has_multiple_instances)) {
            $items[] = ['label' => 'Múltiples instancias', 'value' => __('process.process_pdf_yes')];
        }

        if ($this->isTruthyFlag($filters->alta_manual)) {
            $items[] = ['label' => 'Alta manual', 'value' => __('process.process_pdf_yes')];
        }

        if ($this->isTruthyFlag($filters->removed_from_judicial_branch)) {
            $items[] = ['label' => 'Retirado en Rama', 'value' => __('process.process_pdf_yes')];
        }

        return $items;
    }

    private function formatSeverityFilter(string $severity): string
    {
        return match ($severity) {
            'red' => __('process.processes_list_pdf_semaphore_red'),
            'yellow' => __('process.processes_list_pdf_semaphore_yellow'),
            'green' => __('process.processes_list_pdf_semaphore_green'),
            'none' => __('process.processes_list_pdf_semaphore_none'),
            default => OrganizationProcessStatus::tryFrom($severity)?->getLabel() ?? $severity,
        };
    }

    /**
     * @param  list<array{label: string, value: string}>  $items
     */
    private function addDateFilter(
        array &$items,
        string $label,
        ?string $exact,
        ?string $from,
        ?string $to,
    ): void {
        if ($exact !== null && $exact !== '') {
            $items[] = ['label' => $label, 'value' => $exact];

            return;
        }

        if ($from !== null && $to !== null) {
            $items[] = ['label' => $label, 'value' => "{$from} a {$to}"];
        } elseif ($from !== null) {
            $items[] = ['label' => $label, 'value' => "Desde {$from}"];
        } elseif ($to !== null) {
            $items[] = ['label' => $label, 'value' => "Hasta {$to}"];
        }
    }

    private function isTruthyFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }
}
