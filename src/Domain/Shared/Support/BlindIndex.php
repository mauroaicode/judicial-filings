<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

use RuntimeException;
use Src\Domain\Shared\Enums\BlindIndexType;

/**
 * Deterministic HMAC-SHA256 over normalized sensitive values.
 * Enables exact lookups, token search, and UNIQUE constraints on encrypted columns.
 */
final class BlindIndex
{
    public static function make(BlindIndexType $type, string $value): string
    {
        return hash_hmac('sha256', $type->normalize($value), self::key());
    }

    public static function phone(string $phone): string
    {
        return self::make(BlindIndexType::PHONE, $phone);
    }

    public static function email(string $email): string
    {
        return self::make(BlindIndexType::EMAIL, $email);
    }

    public static function document(string $documentNumber): string
    {
        return self::make(BlindIndexType::DOCUMENT, $documentNumber);
    }

    public static function channelValue(string $channelValue): string
    {
        return self::make(BlindIndexType::CHANNEL_VALUE, $channelValue);
    }

    public static function searchToken(string $token): string
    {
        return self::make(BlindIndexType::SEARCH_TOKEN, $token);
    }

    /**
     * Generates unique HMAC-SHA256 hashes for every searchable token in the given text.
     *
     * @return list<string>
     */
    public static function searchTokens(?string $text): array
    {
        $tokens = SearchTokenNormalizer::tokenize($text);

        if ($tokens === []) {
            return [];
        }

        $key = self::key();

        return array_map(
            static fn (string $token): string => hash_hmac('sha256', $token, $key),
            $tokens,
        );
    }

    private static function key(): string
    {
        $key = config('security.blind_index_key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('BLIND_INDEX_KEY is not configured.');
        }

        if (str_starts_with($key, 'base64:')) {
            return (string) base64_decode(substr($key, 7), true);
        }

        return $key;
    }
}
