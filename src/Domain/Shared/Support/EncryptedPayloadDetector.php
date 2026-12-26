<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * Checks whether a raw database string is already a Laravel encrypted payload (base64 JSON with iv/value/mac).
 * Prevents double-encryption during idempotent migration scripts.
 */
final class EncryptedPayloadDetector
{
    public static function isEncrypted(?string $raw): bool
    {
        if ($raw === null || $raw === '' || strlen($raw) < 40) {
            return false;
        }

        $decoded = base64_decode($raw, true);

        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        if (! is_array($payload)) {
            return false;
        }

        return isset($payload['iv'], $payload['value'], $payload['mac'])
            && is_string($payload['iv'])
            && is_string($payload['value'])
            && is_string($payload['mac']);
    }
}
