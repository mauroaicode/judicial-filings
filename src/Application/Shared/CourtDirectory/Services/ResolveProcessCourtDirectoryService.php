<?php

declare(strict_types=1);

namespace Src\Application\Shared\CourtDirectory\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Src\Application\Shared\CourtDirectory\Resources\CourtDirectoryEntryResource;
use Src\Domain\CourtDirectory\Models\CourtDirectoryEntry;
use Src\Domain\Process\Models\Process;

readonly class ResolveProcessCourtDirectoryService
{
    public function __construct(
        private FindCourtDirectoryByDeskCodeService $findCourtDirectoryByDeskCodeService,
    ) {}

    /**
     * @return array{desk_code: string|null, entries: list<array<string, mixed>>}
     */
    public function handle(Process $process): array
    {
        $deskCode = $this->resolveDeskCode($process);

        if ($deskCode === null) {
            return [
                'desk_code' => null,
                'entries' => [],
            ];
        }

        try {
            $entries = $this->findCourtDirectoryByDeskCodeService->handle($deskCode);
        } catch (ValidationException) {
            return [
                'desk_code' => null,
                'entries' => [],
            ];
        }

        return [
            'desk_code' => $deskCode,
            'entries' => $entries
                ->map(fn (CourtDirectoryEntry $entry): array => CourtDirectoryEntryResource::fromModel($entry)->toArray())
                ->values()
                ->all(),
        ];
    }

    public function resolveDeskCode(Process $process): ?string
    {
        $overrideCode = $this->resolveOverrideDeskCode($process->court);
        if ($overrideCode !== null) {
            return $overrideCode;
        }

        $digits = preg_replace('/\D/', '', (string) $process->process_number) ?? '';

        return strlen($digits) >= 12 ? substr($digits, 0, 12) : null;
    }

    private function resolveOverrideDeskCode(?string $court): ?string
    {
        $normalizedCourt = $this->normalizeCourtName($court);
        if ($normalizedCourt === '') {
            return null;
        }

        /** @var array<string, string> $overrides */
        $overrides = config('court-directory.court_name_desk_code_overrides', []);

        foreach ($overrides as $courtName => $deskCode) {
            if ($this->normalizeCourtName($courtName) === $normalizedCourt) {
                $digits = preg_replace('/\D/', '', (string) $deskCode) ?? '';

                return preg_match('/^\d{12}$/', $digits) === 1 ? $digits : null;
            }
        }

        return null;
    }

    private function normalizeCourtName(?string $court): string
    {
        if ($court === null) {
            return '';
        }

        // Quitar sufijo opcional de departamento entre paréntesis al final, ej. "(Valle del Cauca)".
        $withoutParen = preg_replace('/\s*\([^)]*\)\s*$/u', '', $court) ?? $court;
        $ascii = Str::ascii($withoutParen);
        $upper = mb_strtoupper($ascii);
        $collapsed = preg_replace('/\s+/', ' ', trim($upper)) ?? '';

        return $collapsed;
    }
}
