<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use RuntimeException;
use Src\Application\Shared\EkoguiAudit\DTOs\EkoguiInputRowData;

class EkoguiExcelReaderService
{
    /**
     * Columnas por defecto del informe estándar de EKOGUI (hoja ACTIVOS).
     *
     * @var array<string, string>
     */
    private const DEFAULT_COLUMNS = [
        'ekogui_number' => 'B',
        'radicado' => 'C',
        'jurisdiction' => 'F',
        'action_type' => 'G',
        'initial_court' => 'H',
        'entity' => 'I',
        'entity_role' => 'K',
        'current_court' => 'L',
        'registration_date' => 'M',
        'counterparty_id' => 'P',
        'counterparty_name' => 'Q',
        'counterparty_entity' => 'R',
        'counterparty_natural_person' => 'S',
        'counterparty_legal_person' => 'T',
    ];

    /**
     * @return list<EkoguiInputRowData>
     */
    public function read(string $filePath, string $sheetName = 'ACTIVOS', ?int $limit = null): array
    {
        if (! is_file($filePath)) {
            throw new RuntimeException("El archivo Excel no existe: {$filePath}");
        }

        $reader = IOFactory::createReaderForFile($filePath);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        if (method_exists($reader, 'setLoadSheetsOnly')) {
            $reader->setLoadSheetsOnly([$sheetName]);
        }

        // Restringir la lectura a las primeras 30 columnas (A..AD) evita cargar
        // cientos de columnas vacías o narrativas pesadas de EKOGUI (hasta WWA).
        if (method_exists($reader, 'setReadFilter')) {
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return Coordinate::columnIndexFromString((string) $columnAddress) <= 30;
                }
            });
        }

        $spreadsheet = $reader->load($filePath);
        $sheet = $spreadsheet->getSheetByName($sheetName);

        if ($sheet === null) {
            $available = implode(', ', $spreadsheet->getSheetNames());
            throw new RuntimeException("La hoja '{$sheetName}' no existe en el archivo. Hojas disponibles: {$available}");
        }

        $columnMap = $this->resolveColumnMap($sheet);
        $highestRow = $sheet->getHighestDataRow();

        $rows = [];
        for ($rowNum = 2; $rowNum <= $highestRow; $rowNum++) {
            $radicadoRaw = $this->cellString($sheet, $columnMap['radicado'], $rowNum);
            $entity = $this->nullableCellString($sheet, $columnMap['entity'], $rowNum);
            $ekoguiNumber = $this->nullableCellString($sheet, $columnMap['ekogui_number'], $rowNum);

            if ($radicadoRaw === '' && $entity === null && $ekoguiNumber === null) {
                continue;
            }

            $radicadoDigits = preg_replace('/\D+/', '', $radicadoRaw) ?? '';
            $isValidRadicado = strlen($radicadoDigits) === 23;

            $entityRole = $this->nullableCellString($sheet, $columnMap['entity_role'], $rowNum);
            $counterpartyId = $this->nullableCellString($sheet, $columnMap['counterparty_id'], $rowNum);
            $counterpartyName = $this->nullableCellString($sheet, $columnMap['counterparty_name'], $rowNum);
            $counterpartyEntity = $this->nullableCellString($sheet, $columnMap['counterparty_entity'], $rowNum);
            $counterpartyNatural = $this->nullableCellString($sheet, $columnMap['counterparty_natural_person'], $rowNum);
            $counterpartyLegal = $this->nullableCellString($sheet, $columnMap['counterparty_legal_person'], $rowNum);

            [$expectedPlaintiffs, $expectedDefendants] = $this->extractExpectedSubjects(
                entity: $entity,
                entityRole: $entityRole,
                counterpartyId: $counterpartyId,
                counterpartyName: $counterpartyName,
                counterpartyEntity: $counterpartyEntity,
                counterpartyNatural: $counterpartyNatural,
                counterpartyLegal: $counterpartyLegal,
            );

            $rows[] = new EkoguiInputRowData(
                rowNumber: $rowNum,
                ekoguiNumber: $ekoguiNumber,
                radicadoRaw: $radicadoRaw,
                radicado: $radicadoDigits,
                isValidRadicado: $isValidRadicado,
                jurisdiction: $this->nullableCellString($sheet, $columnMap['jurisdiction'], $rowNum),
                actionType: $this->nullableCellString($sheet, $columnMap['action_type'], $rowNum),
                initialCourt: $this->nullableCellString($sheet, $columnMap['initial_court'], $rowNum),
                entity: $entity,
                entityRole: $entityRole,
                currentCourt: $this->nullableCellString($sheet, $columnMap['current_court'], $rowNum),
                registrationDate: $this->nullableCellString($sheet, $columnMap['registration_date'], $rowNum),
                counterpartyId: $counterpartyId,
                counterpartyName: $counterpartyName,
                counterpartyEntity: $counterpartyEntity,
                counterpartyNaturalPerson: $counterpartyNatural,
                counterpartyLegalPerson: $counterpartyLegal,
                expectedPlaintiffs: $expectedPlaintiffs,
                expectedDefendants: $expectedDefendants,
            );

            if ($limit !== null && $limit > 0 && count($rows) >= $limit) {
                break;
            }
        }

        $spreadsheet->disconnectWorksheets();

        return $rows;
    }

    /**
     * Resuelve las columnas por encabezado de la fila 1 con fallback a las letras estándar de EKOGUI.
     *
     * @return array<string, string>
     */
    private function resolveColumnMap(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $map = self::DEFAULT_COLUMNS;

        $headerPatterns = [
            'ekogui_number' => ['numero ekogui', 'no ekogui'],
            'radicado' => ['codigo unico del proceso', 'radicacion', 'radicado'],
            'jurisdiction' => ['jurisdiccion'],
            'action_type' => ['accion o medio de control'],
            'initial_court' => ['despacho judicial inicial'],
            'entity' => ['entidad'],
            'entity_role' => ['calidad'],
            'current_court' => ['despacho judicial actual'],
            'registration_date' => ['fecha de registro del proceso'],
            'counterparty_id' => ['identificacion contraparte'],
            'counterparty_name' => ['nombre contraparte'],
            'counterparty_entity' => ['contraparte entidad'],
            'counterparty_natural_person' => ['contraparte persona natural'],
            'counterparty_legal_person' => ['contraparte persona juridica'],
        ];

        for ($colIdx = 1; $colIdx <= 30; $colIdx++) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $rawHeader = (string) $sheet->getCell("{$colLetter}1")->getValue();
            $normalized = $this->normalizeHeader($rawHeader);

            if ($normalized === '') {
                continue;
            }

            foreach ($headerPatterns as $key => $patterns) {
                foreach ($patterns as $pattern) {
                    if ($normalized === $pattern || str_starts_with($normalized, $pattern)) {
                        $map[$key] = $colLetter;
                        break 2;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Extrae demandantes y demandados esperados a partir de Entidad + Calidad + columnas de Contraparte.
     *
     * @return array{0: list<array{name: string, identification: string|null}>, 1: list<array{name: string, identification: string|null}>}
     */
    private function extractExpectedSubjects(
        ?string $entity,
        ?string $entityRole,
        ?string $counterpartyId,
        ?string $counterpartyName,
        ?string $counterpartyEntity,
        ?string $counterpartyNatural,
        ?string $counterpartyLegal,
    ): array {
        $counterparties = $this->parseCounterparties(
            counterpartyId: $counterpartyId,
            counterpartyName: $counterpartyName,
            counterpartyEntity: $counterpartyEntity,
            counterpartyNatural: $counterpartyNatural,
            counterpartyLegal: $counterpartyLegal,
        );

        $entityList = [];
        if ($entity !== null && $entity !== '') {
            $entityList[] = [
                'name' => $entity,
                'identification' => null,
            ];
        }

        $roleUpper = mb_strtoupper(trim((string) $entityRole));
        $entityIsPlaintiff = str_contains($roleUpper, 'DEMANDANTE') || str_contains($roleUpper, 'ACCIONANTE');

        if ($entityIsPlaintiff) {
            return [$entityList, $counterparties];
        }

        return [$counterparties, $entityList];
    }

    /**
     * Parsea las columnas de contraparte de EKOGUI:
     * - R (`Contraparte entidad`): valores separados por `\`
     * - S (`Contraparte persona natural`): `IDENTIFICACION/NOMBRE` separados por `\`
     * - T (`Contraparte persona jurídica`): `IDENTIFICACION/NOMBRE` o `/NOMBRE` separados por `\`
     * - Q (`Nombre contraparte`) + P (`Identificación contraparte`): contraparte principal
     *
     * @return list<array{name: string, identification: string|null}>
     */
    private function parseCounterparties(
        ?string $counterpartyId,
        ?string $counterpartyName,
        ?string $counterpartyEntity,
        ?string $counterpartyNatural,
        ?string $counterpartyLegal,
    ): array {
        /** @var array<string, array{name: string, identification: string|null}> $byKey */
        $byKey = [];

        $addSubject = static function (string $name, ?string $id = null) use (&$byKey): void {
            $cleanName = trim((string) preg_replace('/\s+/', ' ', $name));
            if ($cleanName === '' || $cleanName === '-' || $cleanName === 'N/A') {
                return;
            }

            $cleanId = $id !== null ? trim($id) : null;
            if ($cleanId === '') {
                $cleanId = null;
            }

            $key = mb_strtoupper($cleanName);
            if (! isset($byKey[$key])) {
                $byKey[$key] = ['name' => $cleanName, 'identification' => $cleanId];
            } elseif ($byKey[$key]['identification'] === null && $cleanId !== null) {
                $byKey[$key]['identification'] = $cleanId;
            }
        };

        // 1. Persona natural (S): ID/NOMBRE\ID/NOMBRE
        if ($counterpartyNatural !== null && $counterpartyNatural !== '') {
            foreach (explode('\\', $counterpartyNatural) as $segment) {
                $this->parseIdSlashNameSegment($segment, $addSubject);
            }
        }

        // 2. Persona jurídica (T): ID/NOMBRE o /NOMBRE separados por \
        if ($counterpartyLegal !== null && $counterpartyLegal !== '') {
            foreach (explode('\\', $counterpartyLegal) as $segment) {
                $this->parseIdSlashNameSegment($segment, $addSubject);
            }
        }

        // 3. Entidad contraparte (R): NOMBRE\NOMBRE (a veces incluye "ANDJE DDJN")
        if ($counterpartyEntity !== null && $counterpartyEntity !== '') {
            foreach (explode('\\', $counterpartyEntity) as $segment) {
                $trimmed = trim($segment);
                if ($trimmed === '' || mb_strtoupper($trimmed) === 'ANDJE DDJN') {
                    continue;
                }
                $addSubject($trimmed, null);
            }
        }

        // 4. Nombre contraparte principal (Q) + identificación (P)
        if ($counterpartyName !== null && $counterpartyName !== '') {
            $addSubject($counterpartyName, $counterpartyId);
        }

        return array_values($byKey);
    }

    /**
     * @param  callable(string, ?string): void  $addSubject
     */
    private function parseIdSlashNameSegment(string $segment, callable $addSubject): void
    {
        $trimmed = trim($segment);
        if ($trimmed === '') {
            return;
        }

        if (str_contains($trimmed, '/')) {
            [$rawId, $rawName] = explode('/', $trimmed, 2);
            $id = trim($rawId);
            $name = trim($rawName);
            if ($name !== '') {
                $addSubject($name, $id !== '' ? $id : null);
            }

            return;
        }

        $addSubject($trimmed, null);
    }

    private function cellString(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $column, int $row): string
    {
        $value = $sheet->getCell("{$column}{$row}")->getValue();

        if ($value === null) {
            return '';
        }

        return trim((string) $value);
    }

    private function nullableCellString(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $column, int $row): ?string
    {
        $value = $this->cellString($sheet, $column, $row);

        return $value === '' ? null : $value;
    }

    private function normalizeHeader(string $header): string
    {
        $clean = str_replace(["\r", "\n", "\t"], ' ', $header);
        $clean = (string) preg_replace('/\s+/', ' ', trim($clean));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $clean);
        $lower = mb_strtolower($ascii !== false ? $ascii : $clean);

        return trim((string) preg_replace('/[^a-z0-9 ]+/', '', $lower));
    }
}
