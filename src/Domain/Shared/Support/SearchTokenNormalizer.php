<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

use Illuminate\Support\Str;

/**
 * Extracts normalized search tokens from a person or business name so encrypted names
 * can still be searched by whole words through HMAC-SHA256 token blind indexes.
 */
final class SearchTokenNormalizer
{
    private const MIN_TOKEN_LENGTH = 2;

    /**
     * Normalizes a single search token (ASCII-folded, lowercase, alphanumeric only).
     */
    public static function normalizeToken(string $token): string
    {
        $ascii = Str::ascii(trim($token));
        $clean = preg_replace('/[^a-zA-Z0-9]+/', '', $ascii) ?? '';

        return strtolower($clean);
    }

    /**
     * Splits a text into unique normalized search tokens.
     *
     * @return list<string>
     */
    public static function tokenize(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        $ascii = Str::ascii($text);
        $parts = preg_split('/[^a-zA-Z0-9]+/', strtolower($ascii)) ?: [];

        $tokens = [];

        foreach ($parts as $part) {
            if (strlen($part) < self::MIN_TOKEN_LENGTH) {
                continue;
            }

            $tokens[$part] = $part;
        }

        return array_values($tokens);
    }
}
