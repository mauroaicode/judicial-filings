<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Services;

use Src\Application\Shared\EkoguiAudit\DTOs\EkoguiInputRowData;

class EkoguiSubjectComparatorService
{
    public const VERDICT_MATCH = 'COINCIDE';

    public const VERDICT_PARTIAL = 'COINCIDE PARCIAL';

    public const VERDICT_MISMATCH = 'NO COINCIDE';

    public const VERDICT_NO_RAMA_SUBJECTS = 'SIN SUJETOS EN RAMA';

    /**
     * Palabras vacías / sufijos societarios ignorados al comparar nombres.
     *
     * @var list<string>
     */
    private const STOPWORDS = [
        'DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'Y', 'E', 'EN', 'PARA', 'POR', 'CON',
        'SA', 'SAS', 'LTDA', 'EICE', 'ESP', 'CIA', 'SCA', 'SC', 'SE', 'ESAL', 'NIT', 'CC',
    ];

    /**
     * Compara los sujetos procesales esperados en el Excel de EKOGUI contra los
     * sujetos obtenidos de Rama Judicial (agregando los de la pestaña Sujetos y,
     * si vienen vacíos, el resumen del listado inicial).
     *
     * @param  list<array{subject_type: string, name_or_business_name: string, identification: string|null}>  $ramaSubjects
     * @return array{
     *     verdict: string,
     *     entity_match: string,
     *     counterparties_matched: int,
     *     counterparties_total: int,
     *     detail: string
     * }
     */
    public function compare(
        EkoguiInputRowData $inputRow,
        array $ramaSubjects,
        ?string $listSubjectsSummary = null,
    ): array {
        $effectiveSubjects = $ramaSubjects;

        if ($effectiveSubjects === [] && $listSubjectsSummary !== null && trim($listSubjectsSummary) !== '') {
            $effectiveSubjects = $this->parseListSummarySubjects($listSubjectsSummary);
        }

        if ($effectiveSubjects === []) {
            return [
                'verdict' => self::VERDICT_NO_RAMA_SUBJECTS,
                'entity_match' => 'N/A',
                'counterparties_matched' => 0,
                'counterparties_total' => 0,
                'detail' => 'Sin sujetos procesales disponibles en Rama Judicial para comparar.',
            ];
        }

        $ramaPlaintiffs = [];
        $ramaDefendants = [];
        $ramaAll = [];

        foreach ($effectiveSubjects as $subject) {
            $name = trim($subject['name_or_business_name']);
            if ($name === '') {
                continue;
            }

            if ($name === '---') {
                continue;
            }

            $entry = [
                'name' => $name,
                'identification' => isset($subject['identification']) ? trim($subject['identification']) : null,
                'type' => $subject['subject_type'],
            ];
            $ramaAll[] = $entry;

            $typeUpper = mb_strtoupper($entry['type']);
            if (str_contains($typeUpper, 'DEMANDANTE') || str_contains($typeUpper, 'ACCIONANTE')) {
                $ramaPlaintiffs[] = $entry;
            } elseif (str_contains($typeUpper, 'DEMANDADO') || str_contains($typeUpper, 'ACCIONADO')) {
                $ramaDefendants[] = $entry;
            }
        }

        if ($ramaAll === []) {
            return [
                'verdict' => self::VERDICT_NO_RAMA_SUBJECTS,
                'entity_match' => 'N/A',
                'counterparties_matched' => 0,
                'counterparties_total' => 0,
                'detail' => 'Los sujetos devueltos por Rama Judicial están vacíos.',
            ];
        }

        $roleUpper = mb_strtoupper(trim((string) $inputRow->entityRole));
        $entityIsPlaintiff = str_contains($roleUpper, 'DEMANDANTE') || str_contains($roleUpper, 'ACCIONANTE');

        $expectedEntity = $inputRow->entity !== null && trim($inputRow->entity) !== ''
            ? ['name' => $inputRow->entity, 'identification' => null]
            : null;
        $expectedCounterparties = $entityIsPlaintiff
            ? $inputRow->expectedDefendants
            : $inputRow->expectedPlaintiffs;

        $expectedEntityPool = $entityIsPlaintiff ? $ramaPlaintiffs : $ramaDefendants;
        $inverseEntityPool = $entityIsPlaintiff ? $ramaDefendants : $ramaPlaintiffs;

        $entityMatch = 'N/A';
        $notes = [];

        if ($expectedEntity !== null) {
            if ($this->matchesAny($expectedEntity, $expectedEntityPool)) {
                $entityMatch = 'SI';
                $notes[] = 'Entidad coincide como '.($entityIsPlaintiff ? 'Demandante' : 'Demandado');
            } elseif ($this->matchesAny($expectedEntity, $inverseEntityPool) || $this->matchesAny($expectedEntity, $ramaAll)) {
                $entityMatch = 'ROL INVERSO';
                $notes[] = 'Entidad aparece en Rama Judicial pero en rol distinto al de EKOGUI';
            } else {
                $entityMatch = 'NO';
                $notes[] = 'Entidad ('.$expectedEntity['name'].') no encontrada en sujetos de Rama';
            }
        }

        $expectedCounterpartyPool = $entityIsPlaintiff ? $ramaDefendants : $ramaPlaintiffs;
        $matchedCounterparties = 0;
        $matchedInOtherRole = 0;
        $missingNames = [];

        foreach ($expectedCounterparties as $counterparty) {
            if ($this->matchesAny($counterparty, $expectedCounterpartyPool)) {
                $matchedCounterparties++;
            } elseif ($this->matchesAny($counterparty, $ramaAll)) {
                $matchedInOtherRole++;
                $missingNames[] = $counterparty['name'].' (otro rol)';
            } else {
                $missingNames[] = $counterparty['name'];
            }
        }

        $totalCounterparties = count($expectedCounterparties);
        if ($totalCounterparties > 0) {
            $notes[] = "Contrapartes coincidentes en rol esperado: {$matchedCounterparties}/{$totalCounterparties}";
            if ($missingNames !== []) {
                $shown = array_slice($missingNames, 0, 3);
                $suffix = count($missingNames) > 3 ? ' (+'.(count($missingNames) - 3).' más)' : '';
                $notes[] = 'Sin coincidencia exacta: '.implode(', ', $shown).$suffix;
            }
        }

        // Determinar veredicto global
        $entityOk = $entityMatch === 'SI' || $entityMatch === 'N/A';
        $allCounterpartiesOk = $totalCounterparties === 0 || $matchedCounterparties === $totalCounterparties;
        $anyCounterpartyOk = $matchedCounterparties > 0 || $matchedInOtherRole > 0;

        if ($entityOk && $allCounterpartiesOk) {
            $verdict = self::VERDICT_MATCH;
        } elseif ($entityMatch === 'SI' || $entityMatch === 'ROL INVERSO' || $anyCounterpartyOk) {
            $verdict = self::VERDICT_PARTIAL;
        } else {
            $verdict = self::VERDICT_MISMATCH;
        }

        return [
            'verdict' => $verdict,
            'entity_match' => $entityMatch,
            'counterparties_matched' => $matchedCounterparties,
            'counterparties_total' => $totalCounterparties,
            'detail' => implode('. ', $notes).'.',
        ];
    }

    /**
     * @param  array{name: string, identification: string|null}  $expected
     * @param  list<array{name: string, identification: string|null, type: string}>  $candidates
     */
    private function matchesAny(array $expected, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if ($this->subjectsMatch($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{name: string, identification: string|null}  $expected
     * @param  array{name: string, identification: string|null, type: string}  $candidate
     */
    private function subjectsMatch(array $expected, array $candidate): bool
    {
        // 1. Coincidencia por identificación (NIT / CC) cuando ambos la tienen
        $expectedId = $this->normalizeIdentification($expected['identification'] ?? null);
        $candidateId = $this->normalizeIdentification($candidate['identification'] ?? null);

        if ($expectedId !== null && $candidateId !== null && strlen($expectedId) >= 6 && strlen($candidateId) >= 6 && ($expectedId === $candidateId || str_starts_with($expectedId, $candidateId) || str_starts_with($candidateId, $expectedId))) {
            return true;
        }

        // 2. Coincidencia por alias conocido (EMCALI <-> EMPRESAS MUNICIPALES DE CALI)
        $expNorm = $this->normalizeName($expected['name']);
        $candNorm = $this->normalizeName($candidate['name']);

        if ($expNorm === '' || $candNorm === '') {
            return false;
        }

        if ($this->isEmcaliName($expNorm) && $this->isEmcaliName($candNorm)) {
            return true;
        }

        // 3. Igualdad exacta o inclusión directa tras normalización
        if ($expNorm === $candNorm) {
            return true;
        }

        if (strlen($expNorm) >= 8 && strlen($candNorm) >= 8 && (str_contains($candNorm, $expNorm) || str_contains($expNorm, $candNorm))) {
            return true;
        }

        // 4. Coincidencia por tokens (tolera orden invertido Apellidos/Nombres y diferencias menores)
        $expTokens = $this->extractSignificantTokens($expNorm);
        $candTokens = $this->extractSignificantTokens($candNorm);

        if ($expTokens !== [] && $candTokens !== []) {
            $minTokens = min(count($expTokens), count($candTokens));
            $matchedTokens = 0;

            foreach ($expTokens as $et) {
                foreach ($candTokens as $ct) {
                    if ($et === $ct) {
                        $matchedTokens++;
                        break;
                    }

                    // Tolerar 1 error tipográfico en palabras largas (ej. CANABAL vs CANAVAL)
                    if (strlen($et) >= 5 && strlen($ct) >= 5 && levenshtein($et, $ct) <= 1) {
                        $matchedTokens++;
                        break;
                    }
                }
            }

            $coverage = $matchedTokens / $minTokens;
            if ($minTokens >= 2 && $coverage >= 0.75) {
                return true;
            }

            if ($minTokens === 1 && $matchedTokens === 1 && strlen($expTokens[0]) >= 5) {
                return true;
            }
        }

        // 5. Fallback: similar_text
        similar_text($expNorm, $candNorm, $percent);

        return $percent >= 84.0;
    }

    private function isEmcaliName(string $normalizedName): bool
    {
        return str_contains($normalizedName, 'EMCALI')
            || str_contains($normalizedName, 'EMPRESAS MUNICIPALES DE CALI')
            || str_contains($normalizedName, 'EMPRESA MUNICIPAL DE CALI');
    }

    private function normalizeName(string $name): string
    {
        $clean = str_replace(["\r", "\n", "\t"], ' ', $name);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $clean);
        $upper = mb_strtoupper($ascii !== false ? $ascii : $clean);
        $alnum = (string) preg_replace('/[^A-Z0-9 ]+/', ' ', $upper);

        return trim((string) preg_replace('/\s+/', ' ', $alnum));
    }

    private function normalizeIdentification(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $id) ?? '';

        return $digits === '' ? null : $digits;
    }

    /**
     * @return list<string>
     */
    private function extractSignificantTokens(string $normalizedName): array
    {
        $parts = explode(' ', $normalizedName);
        $tokens = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (strlen($part) <= 1) {
                continue;
            }

            if (in_array($part, self::STOPWORDS, true)) {
                continue;
            }

            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Parsea el texto resumen de `sujetosProcesales` del primer listado de Rama Judicial:
     * ej. "Demandante: JUAN PEREZ | Demandado: EMCALI EICE ESP"
     *
     * @return list<array{subject_type: string, name_or_business_name: string, identification: null}>
     */
    private function parseListSummarySubjects(string $summary): array
    {
        $parsed = [];
        $segments = explode('|', $summary);

        foreach ($segments as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '') {
                continue;
            }

            if (str_contains($trimmed, ':')) {
                [$role, $name] = explode(':', $trimmed, 2);
                $role = trim($role);
                $name = trim($name);
                if ($name !== '' && $name !== '---') {
                    $parsed[] = [
                        'subject_type' => $role,
                        'name_or_business_name' => $name,
                        'identification' => null,
                    ];
                }
            }
        }

        return $parsed;
    }
}
