<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * Masks sensitive personal data for logs, audit records, and restricted views (Ley 1581).
 */
final class PiiMasker
{
    public static function email(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return $email;
        }

        $trimmed = trim($email);
        $parts = explode('@', $trimmed, 2);

        if (count($parts) !== 2) {
            return self::generic($trimmed);
        }

        [$local, $domain] = $parts;
        $visible = mb_substr($local, 0, 1);

        return $visible.'***@'.$domain;
    }

    public static function phone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return $phone;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $length = strlen($digits);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        $prefix = str_starts_with(trim($phone), '+') ? '+' : '';
        $visibleStart = substr($digits, 0, min(3, $length - 2));
        $visibleEnd = substr($digits, -2);

        return $prefix.$visibleStart.'****'.$visibleEnd;
    }

    public static function document(?string $document): ?string
    {
        if ($document === null || trim($document) === '') {
            return $document;
        }

        $clean = trim($document);
        $length = mb_strlen($clean);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4).mb_substr($clean, -4);
    }

    public static function ip(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return $ip;
        }

        $trimmed = trim($ip);

        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $octets = explode('.', $trimmed);

            return $octets[0].'.'.$octets[1].'.*.*';
        }

        return mb_substr($trimmed, 0, 6).'****';
    }

    public static function generic(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        $clean = trim($value);
        $length = mb_strlen($clean);

        if ($length <= 2) {
            return str_repeat('*', $length);
        }

        return mb_substr($clean, 0, 1).str_repeat('*', max(2, $length - 2)).mb_substr($clean, -1);
    }
}
