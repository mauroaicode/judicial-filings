<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Src\Application\Shared\EkoguiAudit\DTOs\EkoguiInputRowData;
use Src\Application\Shared\EkoguiAudit\Support\EkoguiAuditStorage;

class EkoguiAuditExcelBuilderService
{
    public function __construct(
        private readonly EkoguiAuditStorage $storage,
        private readonly EkoguiSubjectComparatorService $comparator,
    ) {}

    /**
     * Construye el archivo Excel final de la auditoría a partir del manifiesto
     * y los archivos JSON de resultados por radicado.
     *
     * @return array{
     *     output_path: string,
     *     total_excel_rows: int,
     *     unique_radicados: int,
     *     available: int,
     *     private: int,
     *     not_found: int,
     *     failed: int,
     *     invalid: int,
     *     verdicts: array<string, int>
     * }
     */
    public function buildFromRun(string $runId, ?string $overrideOutputPath = null): array
    {
        $manifest = $this->storage->readManifest($runId);
        $outputPath = $overrideOutputPath ?: (string) ($manifest['output_path'] ?? '');

        if ($outputPath === '') {
            throw new RuntimeException("El manifiesto de run_id={$runId} no tiene output_path.");
        }

        $rawRows = is_array($manifest['rows'] ?? null) ? $manifest['rows'] : [];
        $inputRows = array_map(
            static fn (array $row): EkoguiInputRowData => EkoguiInputRowData::fromArray($row),
            $rawRows,
        );

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setTitle('Auditoría EKOGUI vs Rama Judicial')
            ->setDescription('Verificación de disponibilidad y comparación de sujetos procesales en Rama Judicial');

        // Pestaña 1: Resultados Rama (identificación del proceso + datos del proceso + comparación sujetos)
        $resultsSheet = $spreadsheet->getActiveSheet();
        $resultsSheet->setTitle('Resultados Rama');

        // Pestaña 2: Sujetos Procesales (detalle completo de cada sujeto en Rama Judicial)
        $subjectsSheet = $spreadsheet->createSheet();
        $subjectsSheet->setTitle('Sujetos Procesales');

        // Pestaña 3 (al final): Informe Consulta
        $reportSheet = $spreadsheet->createSheet();
        $reportSheet->setTitle('Informe Consulta');

        $this->writeResultsHeaders($resultsSheet);
        $this->writeSubjectsHeaders($subjectsSheet);

        $resultsRowIdx = 2;
        $subjectsRowIdx = 2;

        // Contadores por radicado único y por fila de Excel
        $radicadoResultsCache = [];
        $uniqueStatusCounts = [
            EkoguiRadicadoConsultService::STATUS_AVAILABLE => 0,
            EkoguiRadicadoConsultService::STATUS_PRIVATE => 0,
            EkoguiRadicadoConsultService::STATUS_NOT_FOUND => 0,
            EkoguiRadicadoConsultService::STATUS_FAILED => 0,
        ];
        $invalidRowsCount = 0;
        $verdictCounts = [
            EkoguiSubjectComparatorService::VERDICT_MATCH => 0,
            EkoguiSubjectComparatorService::VERDICT_PARTIAL => 0,
            EkoguiSubjectComparatorService::VERDICT_MISMATCH => 0,
            EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS => 0,
        ];

        /** @var array<string, int> $failureReasonsGrouped */
        $failureReasonsGrouped = [];
        /** @var list<array{row: int, ekogui: string, radicado: string, status: string, reason: string}> $failedOrMissingDetails */
        $failedOrMissingDetails = [];
        $subjectsExportedRadicados = [];

        foreach ($inputRows as $inputRow) {
            if (! $inputRow->isValidRadicado) {
                $invalidRowsCount++;
                $reason = 'Radicado inválido (se requieren exactamente 23 dígitos; valor: "'.$inputRow->radicadoRaw.'")';
                $failureReasonsGrouped[$reason] = ($failureReasonsGrouped[$reason] ?? 0) + 1;
                $failedOrMissingDetails[] = [
                    'row' => $inputRow->rowNumber,
                    'ekogui' => (string) ($inputRow->ekoguiNumber ?? ''),
                    'radicado' => $inputRow->radicadoRaw,
                    'status' => 'RADICADO INVALIDO',
                    'reason' => $reason,
                ];
                $verdictCounts[EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS]++;

                $this->writeResultRow($resultsSheet, $resultsRowIdx++, [
                    $inputRow->rowNumber,
                    $inputRow->ekoguiNumber,
                    $inputRow->radicadoRaw,
                    '-',
                    'RADICADO INVALIDO',
                    $reason,
                    null, null, null, null, null, null, null, null, null, null, null, null, null,
                    null, null, null, null,
                    $inputRow->entity,
                    $inputRow->entityRole,
                    $inputRow->counterpartyName,
                    $this->formatExpectedSubjects($inputRow->expectedPlaintiffs),
                    $this->formatExpectedSubjects($inputRow->expectedDefendants),
                    EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS,
                    $reason,
                ]);

                continue;
            }

            $radicado = $inputRow->radicado;
            $isFirstOccurrence = ! array_key_exists($radicado, $radicadoResultsCache);

            if ($isFirstOccurrence) {
                $stored = $this->storage->readResult($runId, $radicado);
                if ($stored === null) {
                    $stored = [
                        'radicado' => $radicado,
                        'status' => EkoguiRadicadoConsultService::STATUS_FAILED,
                        'error_reason' => 'Sin resultado registrado (job no ejecutado o interrumpido)',
                        'instances' => [],
                    ];
                }

                $radicadoResultsCache[$radicado] = $stored;

                $statusKey = (string) ($stored['status'] ?? EkoguiRadicadoConsultService::STATUS_FAILED);
                if (isset($uniqueStatusCounts[$statusKey])) {
                    $uniqueStatusCounts[$statusKey]++;
                } else {
                    $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_FAILED]++;
                }
            }

            $consultResult = $radicadoResultsCache[$radicado];
            $status = (string) ($consultResult['status'] ?? EkoguiRadicadoConsultService::STATUS_FAILED);
            $errorReason = isset($consultResult['error_reason']) ? (string) $consultResult['error_reason'] : null;
            $instances = is_array($consultResult['instances'] ?? null) ? $consultResult['instances'] : [];

            if ($status !== EkoguiRadicadoConsultService::STATUS_AVAILABLE) {
                $statusLabel = $this->statusLabel($status);
                $reasonText = $errorReason ?: $statusLabel;

                if ($isFirstOccurrence) {
                    $normalizedReason = $this->groupableReason($statusLabel, $reasonText);
                    $failureReasonsGrouped[$normalizedReason] = ($failureReasonsGrouped[$normalizedReason] ?? 0) + 1;
                }

                $failedOrMissingDetails[] = [
                    'row' => $inputRow->rowNumber,
                    'ekogui' => (string) ($inputRow->ekoguiNumber ?? ''),
                    'radicado' => $radicado,
                    'status' => $statusLabel,
                    'reason' => $reasonText,
                ];
            }

            if ($instances === []) {
                $verdictCounts[EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS]++;

                $this->writeResultRow($resultsSheet, $resultsRowIdx++, [
                    $inputRow->rowNumber,
                    $inputRow->ekoguiNumber,
                    $radicado,
                    '-',
                    $this->statusLabel($status),
                    $errorReason,
                    null, null, null, null, null, null, null, null, null, null, null, null, null,
                    null, null, null, null,
                    $inputRow->entity,
                    $inputRow->entityRole,
                    $inputRow->counterpartyName,
                    $this->formatExpectedSubjects($inputRow->expectedPlaintiffs),
                    $this->formatExpectedSubjects($inputRow->expectedDefendants),
                    EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS,
                    $errorReason ?? 'Sin información disponible en Rama Judicial.',
                ]);

                continue;
            }

            // Reunir sujetos de todas las instancias del radicado como respaldo
            // (Rama Judicial a veces solo llena sujetos en una de las carpetas/instancias)
            $allRadicadoSubjects = $this->collectAllRadicadoSubjects($instances);
            $totalInstances = count($instances);
            $countedVerdictForRow = false;

            foreach ($instances as $idx => $instance) {
                if (! is_array($instance)) {
                    continue;
                }

                $instanceSubjects = is_array($instance['subjects'] ?? null) && $instance['subjects'] !== []
                    ? $instance['subjects']
                    : $allRadicadoSubjects;

                $comparison = $this->comparator->compare(
                    inputRow: $inputRow,
                    ramaSubjects: $instanceSubjects,
                    listSubjectsSummary: isset($instance['list_subjects_summary']) ? (string) $instance['list_subjects_summary'] : null,
                );

                if (! $countedVerdictForRow) {
                    $verdict = $comparison['verdict'];
                    $verdictCounts[$verdict] = ($verdictCounts[$verdict] ?? 0) + 1;
                    $countedVerdictForRow = true;
                }

                [$ramaPlaintiffsStr, $ramaDefendantsStr, $ramaOthersStr] = $this->formatRamaSubjectsByRole($instanceSubjects);

                $instanceIsPrivate = (bool) ($instance['is_private'] ?? false);
                $rowStatus = $instanceIsPrivate ? 'PRIVADO' : 'DISPONIBLE';
                $rowNote = $instanceIsPrivate
                    ? 'Instancia privada en Rama Judicial'
                    : $this->combineInstanceWarnings($instance);

                $this->writeResultRow($resultsSheet, $resultsRowIdx++, [
                    $inputRow->rowNumber,
                    $inputRow->ekoguiNumber,
                    $radicado,
                    ($idx + 1).' de '.$totalInstances,
                    $rowStatus,
                    $rowNote,
                    $instance['process_id'] ?? null,
                    $instance['process_date'] ?? null,
                    $instance['last_activity_date'] ?? null,
                    $instance['court'] ?? null,
                    $instance['department'] ?? null,
                    $instance['speaker'] ?? null,
                    $instance['process_type'] ?? null,
                    $instance['process_class'] ?? null,
                    $instance['subclass_process'] ?? null,
                    $instance['resource'] ?? null,
                    $instance['location'] ?? null,
                    $instance['filing_content'] ?? null,
                    $instanceIsPrivate ? 'Sí' : 'No',
                    $ramaPlaintiffsStr,
                    $ramaDefendantsStr,
                    $ramaOthersStr,
                    $instance['list_subjects_summary'] ?? null,
                    $inputRow->entity,
                    $inputRow->entityRole,
                    $inputRow->counterpartyName,
                    $this->formatExpectedSubjects($inputRow->expectedPlaintiffs),
                    $this->formatExpectedSubjects($inputRow->expectedDefendants),
                    $comparison['verdict'],
                    $comparison['detail'],
                ]);

                // Exportar pestaña de sujetos detallados (una sola vez por radicado único)
                if (! isset($subjectsExportedRadicados[$radicado])) {
                    $ownSubjects = is_array($instance['subjects'] ?? null) ? $instance['subjects'] : [];
                    foreach ($ownSubjects as $subj) {
                        if (! is_array($subj)) {
                            continue;
                        }
                        $this->writeSubjectRow($subjectsSheet, $subjectsRowIdx++, [
                            $radicado,
                            $instance['process_id'] ?? null,
                            $instance['court'] ?? null,
                            $subj['raw_subject_type'] ?: ($subj['subject_type'] ?? ''),
                            $subj['subject_type'] ?? '',
                            $subj['name_or_business_name'] ?? '',
                            $subj['identification'] ?? null,
                            ! empty($subj['is_cited']) ? 'Sí' : 'No',
                        ]);
                    }
                }
            }

            $subjectsExportedRadicados[$radicado] = true;
        }

        // Construir pestaña final: Informe Consulta
        $this->buildReportSheet(
            sheet: $reportSheet,
            manifest: $manifest,
            totalExcelRows: count($inputRows),
            uniqueRadicadosCount: count($radicadoResultsCache),
            uniqueStatusCounts: $uniqueStatusCounts,
            invalidRowsCount: $invalidRowsCount,
            verdictCounts: $verdictCounts,
            failureReasonsGrouped: $failureReasonsGrouped,
            failedOrMissingDetails: $failedOrMissingDetails,
        );

        $this->applySheetFormatting($resultsSheet, 30, $resultsRowIdx - 1);
        $this->applySheetFormatting($subjectsSheet, 8, $subjectsRowIdx - 1);

        // Guardar archivo de forma atómica en el destino
        $outputDir = dirname($outputPath);
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0775, true) && ! is_dir($outputDir)) {
            throw new RuntimeException("No se pudo crear el directorio de salida: {$outputDir}");
        }

        $tmpOutput = $outputPath.'.'.uniqid('tmp_', true).'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpOutput);

        if (! rename($tmpOutput, $outputPath)) {
            @unlink($tmpOutput);
            throw new RuntimeException("No se pudo mover el Excel generado a {$outputPath}");
        }

        $spreadsheet->disconnectWorksheets();

        return [
            'output_path' => $outputPath,
            'total_excel_rows' => count($inputRows),
            'unique_radicados' => count($radicadoResultsCache),
            'available' => $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_AVAILABLE],
            'private' => $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_PRIVATE],
            'not_found' => $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_NOT_FOUND],
            'failed' => $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_FAILED],
            'invalid' => $invalidRowsCount,
            'verdicts' => $verdictCounts,
        ];
    }

    private function writeResultsHeaders(Worksheet $sheet): void
    {
        $headers = [
            'Fila Excel',
            'Número Ekogui',
            'Radicado (23 dígitos)',
            'Instancia',
            'Estado Consulta Rama',
            'Motivo / Observación Consulta',
            'ID Proceso (Rama)',
            'Fecha de Radicación (Rama)',
            'Fecha Última Actuación (Rama)',
            'Despacho (Rama)',
            'Departamento (Rama)',
            'Ponente (Rama)',
            'Tipo de Proceso (Rama)',
            'Clase de Proceso (Rama)',
            'Subclase de Proceso (Rama)',
            'Recurso (Rama)',
            'Ubicación del Expediente (Rama)',
            'Contenido de Radicación (Rama)',
            'Es Privado (Rama)',
            'Demandantes (Rama)',
            'Demandados (Rama)',
            'Otros Sujetos (Rama)',
            'Resumen Sujetos Listado (Rama)',
            'Entidad (Excel EKOGUI)',
            'Calidad Entidad (Excel EKOGUI)',
            'Contraparte Principal (Excel EKOGUI)',
            'Demandantes Esperados (Excel EKOGUI)',
            'Demandados Esperados (Excel EKOGUI)',
            'Comparación Sujetos',
            'Detalle Comparación Sujetos',
        ];

        $this->writeHeaderRow($sheet, $headers);
    }

    private function writeSubjectsHeaders(Worksheet $sheet): void
    {
        $headers = [
            'Radicado (23 dígitos)',
            'ID Proceso (Rama)',
            'Despacho (Rama)',
            'Tipo Sujeto (Original Rama)',
            'Tipo Sujeto (Normalizado)',
            'Nombre o Razón Social',
            'Identificación',
            'Es Emplazado',
        ];

        $this->writeHeaderRow($sheet, $headers);
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeHeaderRow(Worksheet $sheet, array $headers): void
    {
        foreach ($headers as $idx => $title) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}1", $title);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $headerRange = "A1:{$lastCol}1";

        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E78']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);
        $sheet->freezePane('A2');
    }

    /**
     * @param  list<mixed>  $values
     */
    private function writeResultRow(Worksheet $sheet, int $rowIdx, array $values): void
    {
        foreach ($values as $colOffset => $value) {
            $col = Coordinate::stringFromColumnIndex($colOffset + 1);
            $cellAddress = "{$col}{$rowIdx}";

            // Mantener Radicado (col 3) y Número Ekogui (col 2) como texto exacto
            if (($colOffset === 1 || $colOffset === 2) && $value !== null && $value !== '') {
                $sheet->setCellValueExplicit($cellAddress, (string) $value, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue($cellAddress, $value);
            }
        }
    }

    /**
     * @param  list<mixed>  $values
     */
    private function writeSubjectRow(Worksheet $sheet, int $rowIdx, array $values): void
    {
        foreach ($values as $colOffset => $value) {
            $col = Coordinate::stringFromColumnIndex($colOffset + 1);
            $cellAddress = "{$col}{$rowIdx}";

            if (($colOffset === 0 || $colOffset === 6) && $value !== null && $value !== '') {
                $sheet->setCellValueExplicit($cellAddress, (string) $value, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue($cellAddress, $value);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, int>  $uniqueStatusCounts
     * @param  array<string, int>  $verdictCounts
     * @param  array<string, int>  $failureReasonsGrouped
     * @param  list<array{row: int, ekogui: string, radicado: string, status: string, reason: string}>  $failedOrMissingDetails
     */
    private function buildReportSheet(
        Worksheet $sheet,
        array $manifest,
        int $totalExcelRows,
        int $uniqueRadicadosCount,
        array $uniqueStatusCounts,
        int $invalidRowsCount,
        array $verdictCounts,
        array $failureReasonsGrouped,
        array $failedOrMissingDetails,
    ): void {
        $row = 1;

        $sheet->setCellValue("A{$row}", 'INFORME DE CONSULTA EKOGUI VS RAMA JUDICIAL');
        $sheet->mergeCells("A{$row}:E{$row}");
        $sheet->getStyle("A{$row}:E{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E78']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(30);
        $row += 2;

        // Metadatos
        $meta = [
            ['ID de corrida', (string) ($manifest['run_id'] ?? '')],
            ['Archivo origen', (string) ($manifest['input_path'] ?? '')],
            ['Hoja procesada', (string) ($manifest['sheet_name'] ?? 'ACTIVOS')],
            ['Inicio de consulta', (string) ($manifest['started_at'] ?? '')],
            ['Fin / Generación informe', now()->toDateTimeString()],
        ];
        foreach ($meta as [$label, $val]) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $val);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $row++;
        }

        $row++;

        // Tabla 1: Resumen de disponibilidad en Rama Judicial
        $this->writeSectionHeader($sheet, $row++, ['Métrica de Consulta (Rama Judicial)', 'Cantidad', 'Porcentaje']);

        $available = $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_AVAILABLE];
        $private = $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_PRIVATE];
        $notFound = $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_NOT_FOUND];
        $failed = $uniqueStatusCounts[EkoguiRadicadoConsultService::STATUS_FAILED];
        $denom = max(1, $uniqueRadicadosCount);

        $summaryRows = [
            ['Total filas leídas en Excel EKOGUI', $totalExcelRows, '100.0%'],
            ['Radicados únicos válidos (23 dígitos) consultados', $uniqueRadicadosCount, $this->pct($uniqueRadicadosCount, max(1, $totalExcelRows))],
            ['Radicados duplicados en Excel', max(0, $totalExcelRows - $invalidRowsCount - $uniqueRadicadosCount), '-'],
            ['Radicados inválidos (≠ 23 dígitos)', $invalidRowsCount, $this->pct($invalidRowsCount, max(1, $totalExcelRows))],
            ['Disponibles (públicos) en Rama Judicial', $available, $this->pct($available, $denom)],
            ['Privados en Rama Judicial', $private, $this->pct($private, $denom)],
            ['No encontrados en Rama Judicial', $notFound, $this->pct($notFound, $denom)],
            ['Fallidos por error técnico / red / WAF', $failed, $this->pct($failed, $denom)],
        ];

        foreach ($summaryRows as [$label, $count, $pct]) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $count);
            $sheet->setCellValue("C{$row}", $pct);
            $row++;
        }

        $row++;

        // Tabla 2: Resumen de comparación de sujetos procesales
        $this->writeSectionHeader($sheet, $row++, ['Comparación de Sujetos Procesales (por fila EKOGUI)', 'Cantidad', 'Porcentaje']);
        $totalVerdicts = max(1, array_sum($verdictCounts));
        foreach ($verdictCounts as $verdictLabel => $count) {
            $sheet->setCellValue("A{$row}", $verdictLabel);
            $sheet->setCellValue("B{$row}", $count);
            $sheet->setCellValue("C{$row}", $this->pct($count, $totalVerdicts));
            $row++;
        }

        $row++;

        // Tabla 3: Desglose de fallos / no disponibles por motivo
        $this->writeSectionHeader($sheet, $row++, ['Motivo de fallo / no disponibilidad (radicados únicos)', 'Cantidad', '']);
        arsort($failureReasonsGrouped);
        if ($failureReasonsGrouped === []) {
            $sheet->setCellValue("A{$row}", 'Sin fallos ni radicados no encontrados.');
            $sheet->setCellValue("B{$row}", 0);
            $row++;
        } else {
            foreach ($failureReasonsGrouped as $reason => $count) {
                $sheet->setCellValue("A{$row}", $reason);
                $sheet->setCellValue("B{$row}", $count);
                $row++;
            }
        }

        $row++;

        // Tabla 4: Detalle de todos los radicados que fallaron, no se encontraron o son privados
        $this->writeSectionHeader($sheet, $row++, ['Fila Excel', 'Número Ekogui', 'Radicado', 'Estado', 'Motivo']);
        foreach ($failedOrMissingDetails as $item) {
            $sheet->setCellValue("A{$row}", $item['row']);
            $sheet->setCellValueExplicit("B{$row}", $item['ekogui'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $item['radicado'], DataType::TYPE_STRING);
            $sheet->setCellValue("D{$row}", $item['status']);
            $sheet->setCellValue("E{$row}", $item['reason']);
            $row++;
        }

        foreach (['A' => 48, 'B' => 22, 'C' => 28, 'D' => 22, 'E' => 65] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeSectionHeader(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $idx => $title) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}{$row}", $title);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2F5597']],
        ]);
    }

    private function applySheetFormatting(Worksheet $sheet, int $columnCount, int $lastRow): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($columnCount);
        if ($lastRow >= 1) {
            $sheet->setAutoFilter("A1:{$lastCol}{$lastRow}");
        }

        for ($c = 1; $c <= $columnCount; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $sheet->getColumnDimension($col)->setWidth(24);
        }

        // Ajustar columnas clave
        if ($columnCount >= 30) {
            $sheet->getColumnDimension('A')->setWidth(12);
            $sheet->getColumnDimension('B')->setWidth(16);
            $sheet->getColumnDimension('C')->setWidth(26);
            $sheet->getColumnDimension('D')->setWidth(12);
            $sheet->getColumnDimension('E')->setWidth(20);
            $sheet->getColumnDimension('F')->setWidth(36);
            $sheet->getColumnDimension('J')->setWidth(42);
            $sheet->getColumnDimension('T')->setWidth(40);
            $sheet->getColumnDimension('U')->setWidth(40);
            $sheet->getColumnDimension('W')->setWidth(45);
            $sheet->getColumnDimension('AC')->setWidth(20);
            $sheet->getColumnDimension('AD')->setWidth(52);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $instances
     * @return list<array{subject_type: string, name_or_business_name: string, identification: string|null}>
     */
    private function collectAllRadicadoSubjects(array $instances): array
    {
        $all = [];
        $seen = [];

        foreach ($instances as $instance) {
            if (! is_array($instance) || ! is_array($instance['subjects'] ?? null)) {
                continue;
            }

            foreach ($instance['subjects'] as $subject) {
                if (! is_array($subject)) {
                    continue;
                }

                $type = (string) ($subject['subject_type'] ?? '');
                $name = trim((string) ($subject['name_or_business_name'] ?? ''));
                $id = isset($subject['identification']) ? trim((string) $subject['identification']) : null;
                if ($name === '') {
                    continue;
                }

                $key = mb_strtoupper($type).'|'.mb_strtoupper($name).'|'.mb_strtoupper((string) ($id ?? ''));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $all[] = [
                    'subject_type' => $type,
                    'name_or_business_name' => $name,
                    'identification' => $id !== '' ? $id : null,
                ];
            }
        }

        return $all;
    }

    /**
     * @param  list<array{subject_type: string, name_or_business_name: string, identification: string|null}>  $subjects
     * @return array{0: string, 1: string, 2: string}
     */
    private function formatRamaSubjectsByRole(array $subjects): array
    {
        $plaintiffs = [];
        $defendants = [];
        $others = [];

        foreach ($subjects as $s) {
            $name = trim((string) ($s['name_or_business_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $id = isset($s['identification']) && trim((string) $s['identification']) !== ''
                ? ' ('.trim((string) $s['identification']).')'
                : '';
            $label = $name.$id;

            $typeUpper = mb_strtoupper((string) ($s['subject_type'] ?? ''));
            if (str_contains($typeUpper, 'DEMANDANTE') || str_contains($typeUpper, 'ACCIONANTE')) {
                $plaintiffs[] = $label;
            } elseif (str_contains($typeUpper, 'DEMANDADO') || str_contains($typeUpper, 'ACCIONADO')) {
                $defendants[] = $label;
            } else {
                $prefix = trim((string) ($s['subject_type'] ?? ''));
                $others[] = $prefix !== '' ? "{$prefix}: {$label}" : $label;
            }
        }

        return [
            implode(' | ', $plaintiffs),
            implode(' | ', $defendants),
            implode(' | ', $others),
        ];
    }

    /**
     * @param  list<array{name: string, identification: string|null}>  $subjects
     */
    private function formatExpectedSubjects(array $subjects): string
    {
        $parts = [];
        foreach ($subjects as $s) {
            $id = isset($s['identification']) && $s['identification'] !== null && $s['identification'] !== ''
                ? ' ('.$s['identification'].')'
                : '';
            $parts[] = $s['name'].$id;
        }

        return implode(' | ', $parts);
    }

    /**
     * @param  array<string, mixed>  $instance
     */
    private function combineInstanceWarnings(array $instance): ?string
    {
        $warnings = [];
        if (! empty($instance['detail_error'])) {
            $warnings[] = (string) $instance['detail_error'];
        }
        if (! empty($instance['subjects_error'])) {
            $warnings[] = (string) $instance['subjects_error'];
        }

        return $warnings === [] ? null : implode('; ', $warnings);
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            EkoguiRadicadoConsultService::STATUS_AVAILABLE => 'DISPONIBLE',
            EkoguiRadicadoConsultService::STATUS_PRIVATE => 'PRIVADO',
            EkoguiRadicadoConsultService::STATUS_NOT_FOUND => 'NO ENCONTRADO',
            EkoguiRadicadoConsultService::STATUS_INVALID => 'RADICADO INVALIDO',
            default => 'ERROR CONSULTA',
        };
    }

    private function groupableReason(string $statusLabel, string $reason): string
    {
        if (str_contains($reason, '403') || str_contains($reason, '429') || str_contains(mb_strtolower($reason), 'rate limit')) {
            return 'ERROR CONSULTA: Bloqueo WAF / Rate limit (403/429)';
        }

        if (str_contains(mb_strtolower($reason), 'proxy') || str_contains($reason, 'cURL error')) {
            return 'ERROR CONSULTA: Fallo de proxy / conexión HTTP';
        }

        if (str_contains($reason, 'HTTP 5')) {
            return 'ERROR CONSULTA: Error 5xx del Portal de Rama Judicial';
        }

        return "{$statusLabel}: {$reason}";
    }

    private function pct(int $part, int $total): string
    {
        if ($total <= 0) {
            return '0.0%';
        }

        return number_format(($part / $total) * 100, 1).'%';
    }
}
