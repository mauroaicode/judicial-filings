<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * Normalizes identity document numbers (CC, NIT, CE, etc.): uppercase, stripped of dots, spaces, and dashes.
 */
final class DocumentNormalizer
{
    public static function normalize(string $documentNumber): string
    {
        return mb_strtoupper(preg_replace('/[\s.\-]+/', '', trim($documentNumber)) ?? '');
    }
}
