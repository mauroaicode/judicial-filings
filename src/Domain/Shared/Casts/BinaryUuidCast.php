<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

/**
 * Stores a UUID as BINARY(16) and exposes it as its canonical string.
 *
 * The byte layout matches MySQL UUID_TO_BIN(uuid), so rows can be queried in SQL
 * via `WHERE uuid = UUID_TO_BIN('...')` and read via `BIN_TO_UUID(uuid)`.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class BinaryUuidCast implements CastsAttributes
{
    /**
     * Converts the stored 16 bytes into the canonical UUID string.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = (string) $value;

        if (strlen($raw) === 36 && Uuid::isValid($raw)) {
            return $raw;
        }

        return Uuid::fromBytes($raw)->toString();
    }

    /**
     * Converts the UUID string into 16 binary bytes compatible with UUID_TO_BIN().
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = (string) $value;

        if (strlen($raw) === 16 && ! Uuid::isValid($raw)) {
            return $raw;
        }

        if (! Uuid::isValid($raw)) {
            throw new InvalidArgumentException("The [{$key}] attribute must be a valid UUID.");
        }

        return Uuid::fromString($raw)->getBytes();
    }
}
