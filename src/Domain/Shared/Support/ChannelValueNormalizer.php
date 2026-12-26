<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * Normalizes notification channel values (email, WhatsApp/SMS phone, or generic internal channel).
 */
final class ChannelValueNormalizer
{
    public static function normalize(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '@')) {
            return EmailNormalizer::normalize($trimmed);
        }

        $digitsOnly = preg_replace('/[\s\-()]/', '', $trimmed) ?? '';

        if (preg_match('/^\+?\d{8,15}$/', $digitsOnly) === 1) {
            return PhoneNormalizer::toE164($digitsOnly);
        }

        return mb_strtolower($trimmed);
    }
}
