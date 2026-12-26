<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Src\Domain\Shared\Support\EncryptedColumnsRegistry;
use Src\Domain\Shared\Traits\HasBlindIndexes;

it('encrypts every sensitive column declared in EncryptedColumnsRegistry', function (): void {
    foreach (EncryptedColumnsRegistry::definitions() as $definition) {
        /** @var Model $model */
        $model = new $definition['model'];
        $casts = $model->getCasts();

        foreach (array_keys($definition['columns']) as $column) {
            expect($casts[$column] ?? null)
                ->toStartWith('encrypted', "{$definition['model']}::{$column} must use an encrypted cast.");
        }
    }
});

it('declares blind indexes and hides hash columns for every indexed sensitive column', function (): void {
    foreach (EncryptedColumnsRegistry::definitions() as $definition) {
        /** @var Model $model */
        $model = new $definition['model'];
        $usesTrait = in_array(HasBlindIndexes::class, class_uses_recursive($model), true);
        $declared = $usesTrait ? array_keys($model->blindIndexes()) : [];

        foreach ($definition['columns'] as $column => $blindType) {
            if ($blindType === null) {
                expect($declared)->not->toContain($column);

                continue;
            }

            expect($usesTrait)->toBeTrue("{$definition['model']} must use HasBlindIndexes.")
                ->and($declared)->toContain($column)
                ->and($model->getHidden())->toContain($column.'_hash');
        }
    }
});
