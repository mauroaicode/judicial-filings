<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Traits;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Src\Domain\Shared\Casts\BinaryUuidCast;
use Src\Domain\Shared\Support\BinaryUuidSql;

/**
 * Public binary identifier (`uuid` BINARY(16)) compatible with MySQL UUID_TO_BIN() / BIN_TO_UUID().
 *
 * Works seamlessly on both:
 * - Legacy V1 tables whose internal PK is `id CHAR(36)` (copies `id` into `uuid` so V1 and V2 share the same UUID).
 * - New V2 tables whose internal PK is `id BIGINT` (generates a time-ordered UUID v7).
 *
 * @mixin Model
 */
trait HasBinaryUuid
{
    /**
     * Ensures the binary `uuid` column is populated before creation.
     */
    public static function bootHasBinaryUuid(): void
    {
        static::creating(static function (Model $model): void {
            if (filled($model->getAttribute('uuid'))) {
                return;
            }

            $keyName = $model->getKeyName();
            $existingId = $model->getAttribute($keyName);

            if ($existingId instanceof \Stringable) {
                $existingId = (string) $existingId;
                $model->setAttribute($keyName, $existingId);
            }

            if (is_string($existingId) && Str::isUuid($existingId)) {
                $model->setAttribute('uuid', $existingId);

                return;
            }

            $generated = Str::uuid7()->toString();
            $model->setAttribute('uuid', $generated);

            if (! $model->getIncrementing() && $model->getKeyType() === 'string' && blank($existingId)) {
                $model->setAttribute($keyName, $generated);
            }
        });
    }

    /**
     * Registers the binary UUID cast on the `uuid` attribute.
     */
    public function initializeHasBinaryUuid(): void
    {
        $this->mergeCasts(['uuid' => BinaryUuidCast::class]);
    }

    /**
     * Resolves route model binding via MySQL UUID_TO_BIN() whenever binding uses `uuid`.
     *
     * @param  Builder  $query
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBindingQuery($query, $value, $field = null): Builder
    {
        $resolvedField = $field ?? $this->getRouteKeyName();

        if ($resolvedField !== 'uuid') {
            return parent::resolveRouteBindingQuery($query, $value, $field);
        }

        $uuid = (string) $value;

        if (! Str::isUuid($uuid)) {
            return $query->whereRaw(BinaryUuidSql::MATCH_NOTHING);
        }

        return $query->whereRaw(BinaryUuidSql::equals($this->qualifyColumn('uuid')), [$uuid]);
    }
}
