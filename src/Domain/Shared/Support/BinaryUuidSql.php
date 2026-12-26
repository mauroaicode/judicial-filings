<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

/**
 * SQL fragments to compare a BINARY(16) column with UUID strings through MySQL UUID_TO_BIN().
 */
final class BinaryUuidSql
{
    public const MATCH_NOTHING = '1 = 0';

    public static function equals(string $qualifiedColumn): string
    {
        return "{$qualifiedColumn} = UUID_TO_BIN(?)";
    }

    public static function notEquals(string $qualifiedColumn): string
    {
        return "{$qualifiedColumn} != UUID_TO_BIN(?)";
    }

    public static function in(string $qualifiedColumn, int $count): string
    {
        return "{$qualifiedColumn} IN (".implode(', ', array_fill(0, $count, 'UUID_TO_BIN(?)')).')';
    }
}
