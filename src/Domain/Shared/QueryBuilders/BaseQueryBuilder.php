<?php

declare(strict_types=1);

namespace Src\Domain\Shared\QueryBuilders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Src\Domain\Shared\Support\BinaryUuidSql;

/**
 * Shared parent for custom query builders providing MySQL UUID_TO_BIN() lookups on `uuid` BINARY(16).
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
abstract class BaseQueryBuilder extends Builder
{
    /**
     * Filters by the public BINARY(16) identifier using MySQL UUID_TO_BIN().
     * Invalid UUID strings match nothing instead of throwing a database error.
     */
    public function byUuid(string $uuid): static
    {
        if (! Str::isUuid($uuid)) {
            $this->whereRaw(BinaryUuidSql::MATCH_NOTHING);

            return $this;
        }

        $this->whereRaw(BinaryUuidSql::equals($this->qualifyColumn('uuid')), [$uuid]);

        return $this;
    }

    /**
     * Filters by multiple public BINARY(16) identifiers; invalid values are ignored.
     *
     * @param  list<string>  $uuids
     */
    public function byUuids(array $uuids): static
    {
        $validUuids = array_values(array_filter($uuids, Str::isUuid(...)));

        if ($validUuids === []) {
            $this->whereRaw(BinaryUuidSql::MATCH_NOTHING);

            return $this;
        }

        $this->whereRaw(BinaryUuidSql::in($this->qualifyColumn('uuid'), count($validUuids)), $validUuids);

        return $this;
    }
}
