<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Enums;

use Src\Domain\Shared\Support\ChannelValueNormalizer;
use Src\Domain\Shared\Support\DocumentNormalizer;
use Src\Domain\Shared\Support\EmailNormalizer;
use Src\Domain\Shared\Support\PhoneNormalizer;
use Src\Domain\Shared\Support\SearchTokenNormalizer;

/**
 * Kind of value behind a blind index. Defines how values are normalized before HMAC-SHA256 hashing.
 */
enum BlindIndexType: string
{
    case PHONE = 'phone';
    case EMAIL = 'email';
    case DOCUMENT = 'document';
    case CHANNEL_VALUE = 'channel_value';
    case SEARCH_TOKEN = 'search_token';

    public function normalize(string $value): string
    {
        return match ($this) {
            self::PHONE => PhoneNormalizer::toE164($value),
            self::EMAIL => EmailNormalizer::normalize($value),
            self::DOCUMENT => DocumentNormalizer::normalize($value),
            self::CHANNEL_VALUE => ChannelValueNormalizer::normalize($value),
            self::SEARCH_TOKEN => SearchTokenNormalizer::normalizeToken($value),
        };
    }
}
