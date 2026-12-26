<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Traits;

use Illuminate\Database\Eloquent\Model;
use Src\Domain\Shared\Enums\BlindIndexType;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * Automatically computes `{attribute}_hash` blind indexes on save for every encrypted attribute
 * declared in `blindIndexes()`. Services and controllers never compute hashes directly.
 *
 * @mixin Model
 */
trait HasBlindIndexes
{
    /**
     * Encrypted attributes that maintain a blind index column (`{attribute}_hash`).
     *
     * @return array<string, BlindIndexType>
     */
    abstract public function blindIndexes(): array;

    public static function bootHasBlindIndexes(): void
    {
        static::saving(static function (self $model): void {
            $model->fillBlindIndexes();
        });
    }

    /**
     * Recomputes the hash for every dirty (or missing) indexed attribute.
     */
    public function fillBlindIndexes(bool $force = false): void
    {
        foreach ($this->blindIndexes() as $attribute => $type) {
            $hashColumn = $attribute.'_hash';

            if (! $force && ! $this->isDirty($attribute) && $this->getAttribute($hashColumn) !== null) {
                continue;
            }

            if (! $force && ! $this->isDirty($attribute) && blank($this->getAttribute($attribute))) {
                continue;
            }

            $value = $this->getAttribute($attribute);

            $this->setAttribute(
                $hashColumn,
                blank($value) ? null : BlindIndex::make($type, (string) $value),
            );
        }
    }
}
