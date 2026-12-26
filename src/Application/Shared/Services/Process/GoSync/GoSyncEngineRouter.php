<?php

declare(strict_types=1);

namespace Src\Application\Shared\Services\Process\GoSync;

use Illuminate\Support\Collection;

/**
 * Routes daily judicial sync radicados according to JUDICIAL_SYNC_ENGINE (.env):
 * - horizon (default): 100% Laravel Horizon Bus::batch (existing behavior, untouched)
 * - go: 100% Go Sync Engine via Redis Streams
 * - canary: deterministic percentage split based on crc32(radicado) % 100
 */
final readonly class GoSyncEngineRouter
{
    public const ENGINE_HORIZON = 'horizon';

    public const ENGINE_CANARY = 'canary';

    public const ENGINE_GO = 'go';

    public function engine(): string
    {
        $raw = strtolower(trim((string) config('judicial-sync.engine', self::ENGINE_HORIZON)));

        return match ($raw) {
            self::ENGINE_GO, self::ENGINE_CANARY, self::ENGINE_HORIZON => $raw,
            default => self::ENGINE_HORIZON,
        };
    }

    public function canaryPercent(): int
    {
        return max(0, min(100, (int) config('judicial-sync.go_canary_percent', 10)));
    }

    public function usesGo(): bool
    {
        $engine = $this->engine();

        return $engine === self::ENGINE_GO || ($engine === self::ENGINE_CANARY && $this->canaryPercent() > 0);
    }

    /**
     * @param  Collection<int, mixed>|list<string>  $processNumbers
     * @return array{go: list<string>, horizon: list<string>}
     */
    public function partition(Collection|array $processNumbers): array
    {
        $numbers = $processNumbers instanceof Collection
            ? $processNumbers->map(static fn (mixed $v): string => (string) $v)->values()->all()
            : array_map(static fn (mixed $v): string => $v, $processNumbers);

        $engine = $this->engine();

        if ($engine === self::ENGINE_HORIZON) {
            return ['go' => [], 'horizon' => $numbers];
        }

        if ($engine === self::ENGINE_GO) {
            return ['go' => $numbers, 'horizon' => []];
        }

        $percent = $this->canaryPercent();
        $go = [];
        $horizon = [];

        foreach ($numbers as $number) {
            // Unsigned crc32 keeps deterministic routing across 32/64-bit platforms.
            $bucket = (int) (sprintf('%u', crc32($number)) % 100);
            if ($bucket < $percent) {
                $go[] = $number;
            } else {
                $horizon[] = $number;
            }
        }

        return ['go' => $go, 'horizon' => $horizon];
    }
}
