<?php

declare(strict_types=1);

namespace Src\Application\Admin\Process\Exports;

use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Src\Application\Admin\Process\Data\AdminProcessExportData;
use Src\Application\Admin\Process\Support\AdminProcessExportQueryService;

class AdminProcessesExcelExport implements FromGenerator, ShouldAutoSize, WithHeadings, WithStrictNullComparison, WithTitle
{
    private int $rowNumber = 0;

    public function __construct(
        private readonly AdminProcessExportData $filters,
        private readonly AdminProcessExportQueryService $queryService,
    ) {}

    public function title(): string
    {
        return 'Procesos';
    }

    public function generator(): Generator
    {
        foreach ($this->queryService->yieldRows($this->filters) as $row) {
            $this->rowNumber++;

            yield [$this->rowNumber, ...array_values($row)];
        }
    }

    public function rowCount(): int
    {
        return $this->rowNumber;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        $headings = [
            '#',
            'Número de radicado',
            'Organización',
            'Despacho',
            'Clase de proceso',
            'Rol abogado',
            'Semáforo',
            'Estado seguimiento',
            'Estado judicial',
            'Última actuación',
        ];

        if ($this->filters->include_plaintiffs) {
            $headings[] = 'Demandante';
        }

        if ($this->filters->include_defendants) {
            $headings[] = 'Demandado';
        }

        if ($this->filters->include_other_subjects) {
            $headings[] = 'Otros sujetos';
        }

        return $headings;
    }
}
