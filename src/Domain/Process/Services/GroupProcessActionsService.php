<?php

declare(strict_types=1);

namespace Src\Domain\Process\Services;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

class GroupProcessActionsService
{
    /**
     * Pair fijaciones with their corresponding autos.
     *
     * A pair is only valid on the same calendar day. Exclusive 1-to-1 matching
     * runs first (annotation, then cons_action). Leftover same-day autos then
     * attach to that day's fijación so one estado can cover several autos.
     * Leftover autos never claim a fijación from another day.
     *
     * @param  Collection  $actions  The actions to pair and return.
     * @param  Collection|null  $context  Extra actions used only as pairing context (not returned).
     *                                    Pass the items from the next page to enable cross-page pairing.
     */
    public function handle(Collection $actions, ?Collection $context = null): Collection
    {
        if ($context instanceof Collection && $context->isNotEmpty()) {
            $merged = $actions->merge($context)->values();
            $data = $merged->toArray();
            $count = count($data);

            $this->processPairing($data, $count, true);
            $this->processPairing($data, $count, false);
            $this->attachLeftoverSameDayAutos($data, $count);

            $primaryCount = $actions->count();
            $primary = array_slice($data, 0, $primaryCount);

            return collect($primary);
        }

        $data = $actions->toArray();
        $count = count($data);

        $this->processPairing($data, $count, true);
        $this->processPairing($data, $count, false);
        $this->attachLeftoverSameDayAutos($data, $count);

        return collect($data);
    }

    /**
     * Pairing plus consolidado rows: one Fijación+Auto line per same-day auto.
     *
     * Process detail uses {@see handle()} (badge on each auto). Actuaciones recientes
     * and the email need {@see handleForConsolidado()} so leftover autos are not
     * shown as unpaired.
     */
    public function handleForConsolidado(Collection $actions, ?Collection $context = null): Collection
    {
        $primaryIds = $actions
            ->map(fn (array $row): mixed => $row['process_action_id'] ?? $row['id'] ?? null)
            ->filter(fn (mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        // Legacy digest JSON has no process_action_id. Sibling context would pair
        // against other actuaciones of the same radicado and then drop every row.
        $useContext = $context instanceof Collection && $context->isNotEmpty() && $primaryIds !== [];

        $all = $useContext ? $actions->merge($context)->values() : $actions;
        $taggedAll = $this->handle($all);
        $expanded = $this->expandFijacionesToOneRowPerAuto($taggedAll);

        if (! $useContext) {
            return $expanded;
        }

        return $expanded
            ->filter(function (array $row) use ($primaryIds): bool {
                $id = $row['process_action_id'] ?? $row['id'] ?? null;
                $notifiedId = $row['notified_action_id'] ?? null;

                if (! empty($row['is_merged'])) {
                    return (is_string($notifiedId) && in_array($notifiedId, $primaryIds, true))
                        || (is_string($id) && in_array($id, $primaryIds, true));
                }

                return is_string($id) && in_array($id, $primaryIds, true);
            })
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $tagged
     * @return Collection<int, array<string, mixed>>
     */
    private function expandFijacionesToOneRowPerAuto(Collection $tagged): Collection
    {
        $claimedAutoIds = [];
        $rows = collect();

        foreach ($tagged as $item) {
            $itemId = $item['process_action_id'] ?? $item['id'] ?? null;
            $linkedAutos = $tagged
                ->filter(fn (array $candidate): bool => $itemId !== null
                    && ($candidate['fijacion_action_id'] ?? null) === $itemId)
                ->values();

            $alreadyMerged = ! empty($item['is_merged']);

            if ($linkedAutos->isEmpty() && ! $alreadyMerged && isset($item['notified_action_id'])) {
                $auto = $tagged->firstWhere('process_action_id', $item['notified_action_id']);
                if (is_array($auto)) {
                    $linkedAutos = collect([$auto]);
                }
            }

            if ($alreadyMerged) {
                $rows->push($item);
                $notifiedId = $item['notified_action_id'] ?? null;
                if (is_string($notifiedId) && $notifiedId !== '') {
                    $claimedAutoIds[] = $notifiedId;
                }

                foreach ($linkedAutos as $auto) {
                    $autoId = $auto['process_action_id'] ?? $auto['id'] ?? null;
                    if ($autoId === $notifiedId) {
                        continue;
                    }

                    if (is_string($autoId) && $autoId !== '') {
                        $claimedAutoIds[] = $autoId;
                    }

                    $rows->push($this->mergeFijacionWithAuto($item, $auto, keepFijacionProcessActionId: false));
                }

                continue;
            }

            if ($linkedAutos->isEmpty()) {
                $rows->push($item);

                continue;
            }

            foreach ($linkedAutos as $index => $auto) {
                $autoId = $auto['process_action_id'] ?? $auto['id'] ?? null;
                if (is_string($autoId) && $autoId !== '') {
                    $claimedAutoIds[] = $autoId;
                }

                $rows->push($this->mergeFijacionWithAuto($item, $auto, keepFijacionProcessActionId: $index === 0));
            }
        }

        return $rows->reject(function (array $item) use ($claimedAutoIds): bool {
            if (! empty($item['is_merged'])) {
                return false;
            }

            $id = $item['process_action_id'] ?? $item['id'] ?? null;

            return is_string($id) && in_array($id, $claimedAutoIds, true);
        })->values();
    }

    /**
     * @param  array<string, mixed>  $fijacion
     * @param  array<string, mixed>  $auto
     * @return array<string, mixed>
     */
    private function mergeFijacionWithAuto(array $fijacion, array $auto, bool $keepFijacionProcessActionId): array
    {
        $fijacionId = $fijacion['process_action_id'] ?? $fijacion['id'] ?? null;
        $autoId = $auto['process_action_id'] ?? $auto['id'] ?? null;
        $linkedActionText = $auto['action_text'] ?? $auto['action'] ?? null;
        $fijacionText = $fijacion['action_text'] ?? $fijacion['action'] ?? null;

        $fijacion['is_merged'] = true;
        $fijacion['linked_action_text'] = $linkedActionText;
        $fijacion['linked_action_type'] = self::resolveLinkedDecisionType(is_string($linkedActionText) ? $linkedActionText : null);
        $fijacion['fijacion_type'] = self::resolveFijacionType(is_string($fijacionText) ? $fijacionText : null);
        $fijacion['linked_annotation'] = $auto['annotation'] ?? null;
        $fijacion['notified_action_id'] = $autoId;
        $fijacion['is_alert'] = ($fijacion['is_alert'] ?? false) || ($auto['is_alert'] ?? false);
        $fijacion['matched_keywords'] = collect([$fijacion['matched_keywords'] ?? null, $auto['matched_keywords'] ?? null])
            ->filter()
            ->unique()
            ->implode(', ');

        if (! $keepFijacionProcessActionId) {
            $fijacion['process_action_id'] = $autoId ?? $fijacionId;
        }

        return $fijacion;
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     */
    private function processPairing(array &$data, int $count, bool $highPriorityOnly): void
    {
        for ($i = 0; $i < $count; $i++) {
            if (isset($data[$i]['notified_action_id'])) {
                continue;
            }

            if (! $this->isFijacion($data[$i])) {
                continue;
            }

            if ($highPriorityOnly && ! $this->isHighPriorityFijacion($data[$i])) {
                continue;
            }

            $bestIndex = null;
            $bestScore = null;

            for ($j = 0; $j < $count; $j++) {
                if ($i === $j) {
                    continue;
                }

                if (isset($data[$j]['fijacion_action_id'])) {
                    continue;
                }

                if (! $this->isEligiblePair($data[$i], $data[$j])) {
                    continue;
                }

                $score = $this->pairScore($data[$i], $data[$j]);
                if ($bestScore === null || $score > $bestScore) {
                    $bestScore = $score;
                    $bestIndex = $j;
                }
            }

            if ($bestIndex === null) {
                continue;
            }

            $fijId = $data[$i]['process_action_id'] ?? $data[$i]['id'] ?? null;
            $autoId = $data[$bestIndex]['process_action_id'] ?? $data[$bestIndex]['id'] ?? null;

            if ($fijId && $autoId) {
                $this->linkFijacionToAuto($data[$i], $data[$bestIndex], $fijId, $autoId);
            }
        }
    }

    /**
     * After exclusive pairs, bind leftover same-day autos to that day's fijación.
     *
     * @param  array<int, array<string, mixed>>  $data
     */
    private function attachLeftoverSameDayAutos(array &$data, int $count): void
    {
        for ($j = 0; $j < $count; $j++) {
            if (isset($data[$j]['fijacion_action_id'])) {
                continue;
            }

            if ($this->isFijacion($data[$j])) {
                continue;
            }

            $otherText = (string) ($data[$j]['action_text'] ?? $data[$j]['action'] ?? '');
            if (! $this->looksLikeLinkedDecision($otherText)) {
                continue;
            }

            $bestIndex = null;
            $bestScore = null;

            for ($i = 0; $i < $count; $i++) {
                if ($i === $j) {
                    continue;
                }

                if (! $this->isFijacion($data[$i])) {
                    continue;
                }

                if (! $this->isEligiblePair($data[$i], $data[$j])) {
                    continue;
                }

                $score = $this->pairScore($data[$i], $data[$j]);
                if ($bestScore === null || $score > $bestScore) {
                    $bestScore = $score;
                    $bestIndex = $i;
                }
            }

            if ($bestIndex === null) {
                continue;
            }

            $fijId = $data[$bestIndex]['process_action_id'] ?? $data[$bestIndex]['id'] ?? null;
            $autoId = $data[$j]['process_action_id'] ?? $data[$j]['id'] ?? null;

            if ($fijId && $autoId) {
                $this->linkFijacionToAuto($data[$bestIndex], $data[$j], (string) $fijId, (string) $autoId);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fijacion
     * @param  array<string, mixed>  $auto
     */
    private function linkFijacionToAuto(array &$fijacion, array &$auto, string $fijId, string $autoId): void
    {
        $auto['fijacion_action_id'] = $fijId;

        $ids = $fijacion['notified_action_ids'] ?? [];
        if (! is_array($ids)) {
            $ids = [];
        }

        if (! in_array($autoId, $ids, true)) {
            $ids[] = $autoId;
        }

        $fijacion['notified_action_ids'] = $ids;
        $fijacion['notified_action_id'] ??= $autoId;

        $autoText = $auto['action_text'] ?? $auto['action'] ?? null;
        $fijacionText = $fijacion['action_text'] ?? $fijacion['action'] ?? null;
        $auto['linked_action_type'] = self::resolveLinkedDecisionType(is_string($autoText) ? $autoText : null);
        $fijacion['fijacion_type'] = self::resolveFijacionType(is_string($fijacionText) ? $fijacionText : null);
    }

    /**
     * Resolve whether a linked decision title is a Sentencia/Fallo or an Auto.
     *
     * @return 'sentencia'|'auto'
     */
    public static function resolveLinkedDecisionType(?string $actionText): string
    {
        if (! is_string($actionText) || trim($actionText) === '') {
            return 'auto';
        }

        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $actionText)), 'UTF-8');

        // Un auto que menciona "sentencia" (ej. "Auto concede apelación sentencia") sigue siendo Auto.
        if (preg_match('/^(?:[-•]\s*)?auto\b/u', $normalized) === 1) {
            return 'auto';
        }

        if (str_contains($normalized, 'sentencia') || preg_match('/\bfallo\b/u', $normalized) === 1) {
            return 'sentencia';
        }

        return 'auto';
    }

    /**
     * Resolve whether a fijación notifies via Edicto, Estado or another notification channel.
     *
     * @return 'edicto'|'estado'|'notificacion'
     */
    public static function resolveFijacionType(?string $actionText): string
    {
        if (! is_string($actionText) || trim($actionText) === '') {
            return 'notificacion';
        }

        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $actionText)), 'UTF-8');

        if (str_contains($normalized, 'edicto')) {
            return 'edicto';
        }

        if (str_contains($normalized, 'estado') || str_contains($normalized, 'fijacion en lista') || str_contains($normalized, 'fijación en lista')) {
            return 'estado';
        }

        return 'notificacion';
    }

    private function isHighPriorityFijacion(array $action): bool
    {
        if (! $this->isFijacion($action)) {
            return false;
        }

        $text = $this->normalizeText((string) ($action['action_text'] ?? $action['action'] ?? ''));

        return str_contains($text, 'estado')
            || str_contains($text, 'edicto')
            || str_contains($text, 'fijacion en lista')
            || str_contains($text, 'fijación en lista');
    }

    private function isFijacion(array $action): bool
    {
        $text = $this->normalizeText((string) ($action['action_text'] ?? $action['action'] ?? ''));
        if ($text === '') {
            return false;
        }

        // Un auto, sentencia, fallo o trámite administrativo nunca es una fijación/notificación de estado.
        if (preg_match('/^(?:[-•]\s*)?(auto\b|sentencia\b|fallo\b|a\s+notificaciones\b|a\s+citador\b|informe\s+de\b|recepci[oó]n\b|entrega\s+|oficio\b|env[ií]o\s+oficio\b|cambio\s+para\b)/u', $text) === 1) {
            return false;
        }

        // Desfijaciones puras o fijaciones de fecha/litigio/audiencia no son fijaciones de estado.
        if (
            (str_contains($text, 'desfijaci') && ! str_contains($text, 'fijación y desfijación de estado') && ! str_contains($text, 'fijacion y desfijacion de estado'))
            || str_contains($text, 'fijacion de fecha')
            || str_contains($text, 'fijación de fecha')
            || str_contains($text, 'fijacion de litigio')
            || str_contains($text, 'fijación de litigio')
            || str_contains($text, 'fijacion audiencia')
            || str_contains($text, 'fijación audiencia')
        ) {
            return false;
        }

        foreach ([
            'fijacion estado',
            'fijación estado',
            'fijacion estados',
            'fijación estados',
            'fijacion de estado',
            'fijación de estado',
            'fijacion y desfijacion de estado',
            'fijación y desfijación de estado',
            'notificacion por estado',
            'notificación por estado',
            'notificacion estado',
            'notificación estado',
            'publicacion estado',
            'publicación estado',
            'publicacion de estado',
            'publicación de estado',
            'fijacion en lista',
            'fijación en lista',
            'notificacion por edicto',
            'notificación por edicto',
            'notificacio por edicto',
            'fijacion edicto',
            'fijación edicto',
            'fijacion de edicto',
            'fijación de edicto',
            'fijacio de edicto',
            'se fija edicto',
            'por edicto',
            'notificacion',
            'notificación',
            'notificacio personal',
        ] as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return $text === 'edicto';
    }

    private function isEligiblePair(array $action1, array $action2): bool
    {
        $rad1 = $action1['process_number'] ?? '';
        $rad2 = $action2['process_number'] ?? '';
        if ($rad1 === '' || $rad1 !== $rad2) {
            return false;
        }

        $isFij1 = $this->isFijacion($action1);
        $isFij2 = $this->isFijacion($action2);

        if ($isFij1 === $isFij2) {
            return false;
        }

        $other = $isFij1 ? $action2 : $action1;
        $otherText = (string) ($other['action_text'] ?? $other['action'] ?? '');

        if (! $this->looksLikeLinkedDecision($otherText)) {
            return false;
        }

        $date1 = $this->resolveDate($action1);
        $date2 = $this->resolveDate($action2);

        if (! $date1 instanceof \Illuminate\Support\Carbon || ! $date2 instanceof \Illuminate\Support\Carbon) {
            return false;
        }

        return $date1->isSameDay($date2);
    }

    /**
     * Higher is better. Prefer annotation/content match, then closer cons_action.
     *
     * @param  array<string, mixed>  $fijacion
     * @param  array<string, mixed>  $auto
     */
    private function pairScore(array $fijacion, array $auto): int
    {
        $score = 0;

        $autoText = $this->normalizeText((string) ($auto['action_text'] ?? $auto['action'] ?? ''));
        $fijAnnotation = $this->normalizeText((string) ($fijacion['annotation'] ?? ''));

        if ($autoText !== '' && $fijAnnotation !== '' && str_contains($fijAnnotation, $autoText)) {
            $score += 1000;
        }

        $cons1 = (int) ($fijacion['cons_action'] ?? 0);
        $cons2 = (int) ($auto['cons_action'] ?? 0);

        if ($cons1 > 0 && $cons2 > 0) {
            $score += max(0, 100 - abs($cons1 - $cons2));
        }

        return $score;
    }

    private function looksLikeLinkedDecision(string $text): bool
    {
        $normalized = $this->normalizeText($text);

        foreach ([
            'auto',
            'sentencia',
            'fallo',
            'edicto',
            'traslado',
            'decide',
            'resuelve',
            'requiere',
            'reconoce',
            'admite',
            'resolución',
            'resolucion',
            'rechaza',
            'niega',
            'ordena',
            'decreta',
            'inadmite',
            'condena',
            'tener por',
            'obedezcase',
            'obedézcase',
            'estese',
            'estése',
            'abstiene',
            'acepta',
            'terminacion',
            'terminación',
            'termina',
            'concede',
            'aprueba',
            'libra',
            'declara',
            'suspende',
            'avoca',
            'fija fecha',
            'corrige',
            'aclara',
            'modifica',
            'revoca',
            'confirma',
            'repone',
            'pone en conocimiento',
            'corre traslado',
        ] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeText(string $text): string
    {
        $collapsed = (string) preg_replace('/\s+/u', ' ', trim($text));

        return mb_strtolower($collapsed, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function resolveDate(array $action): ?Carbon
    {
        foreach (['registration_date_iso', 'action_date_iso', 'registration_date', 'action_date'] as $key) {
            $parsed = $this->parseDate($action[$key] ?? null);
            if ($parsed instanceof Carbon) {
                return $parsed;
            }
        }

        return null;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->startOfDay();
        }

        if ($value instanceof DateTimeInterface) {
            return Date::instance(\DateTimeImmutable::createFromInterface($value))->startOfDay();
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || in_array($trimmed, ['-', '---', '—', 'n/a', 'N/A'], true)) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed) === 1) {
            try {
                return Date::parse($trimmed)->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        }

        if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $trimmed) === 1) {
            $parsed = Date::createFromFormat('d/m/Y', $trimmed);

            return $parsed instanceof Carbon ? $parsed->startOfDay() : null;
        }

        return $this->parseSpanishLongDate($trimmed);
    }

    private function parseSpanishLongDate(string $value): ?Carbon
    {
        if (preg_match('/^(\d{1,2})\s+de\s+(\p{L}+)\s+de\s+(\d{4})/ui', $value, $matches) !== 1) {
            return null;
        }

        $months = [
            'enero' => 1,
            'febrero' => 2,
            'marzo' => 3,
            'abril' => 4,
            'mayo' => 5,
            'junio' => 6,
            'julio' => 7,
            'agosto' => 8,
            'septiembre' => 9,
            'setiembre' => 9,
            'octubre' => 10,
            'noviembre' => 11,
            'diciembre' => 12,
        ];

        $month = $months[mb_strtolower($matches[2])] ?? null;
        if ($month === null) {
            return null;
        }

        $day = (int) $matches[1];
        $year = (int) $matches[3];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return Date::create($year, $month, $day)->startOfDay();
    }
}
