<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * Normalizes phone numbers to E.164 format (+573XXXXXXXXX for 10-digit Colombian numbers).
 */
final class PhoneNormalizer
{
    private const COLOMBIA_CODE = '57';

    private const NATIONAL_LENGTH = 10;

    public static function toE164(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (strlen($digits) === self::NATIONAL_LENGTH) {
            return '+'.self::COLOMBIA_CODE.$digits;
        }

        return '+'.$digits;
    }
}
