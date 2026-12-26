<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Process\Models\Process;

it('stores binary uuid as 16 bytes compatible with MySQL UUID_TO_BIN and BIN_TO_UUID', function (): void {
    $organization = Organization::factory()->create();

    expect(Str::isUuid($organization->uuid))->toBeTrue()
        ->and($organization->uuid)->toBe($organization->id);

    $row = DB::selectOne(
        'SELECT LENGTH(uuid) AS bytes, BIN_TO_UUID(uuid) AS readable FROM organizations WHERE uuid = UUID_TO_BIN(?)',
        [$organization->uuid],
    );

    expect($row)->not->toBeNull()
        ->and((int) $row->bytes)->toBe(16)
        ->and($row->readable)->toBe($organization->uuid);
});

it('finds models by binary uuid using byUuid and byUuids', function (): void {
    $first = Process::factory()->create();
    $second = Process::factory()->create();
    $third = Process::factory()->create();

    expect(Process::query()->byUuid($first->uuid)->sole()->id)->toBe($first->id);

    $foundIds = Process::query()
        ->byUuids([$first->uuid, $third->uuid, 'invalid-uuid'])
        ->pluck('id')
        ->all();

    expect($foundIds)->toEqualCanonicalizing([$first->id, $third->id])
        ->not->toContain($second->id);
});

it('returns empty result for invalid uuid instead of throwing SQL error', function (): void {
    Organization::factory()->create();

    expect(Organization::query()->byUuid('1 OR 1=1')->exists())->toBeFalse()
        ->and(Organization::query()->byUuids(['not-a-uuid'])->exists())->toBeFalse();
});

it('resolves explicit uuid route binding through UUID_TO_BIN', function (): void {
    $organization = Organization::factory()->create();

    $resolved = (new Organization)->resolveRouteBinding($organization->uuid, 'uuid');
    $invalid = (new Organization)->resolveRouteBinding('not-a-uuid', 'uuid');

    expect($resolved?->id)->toBe($organization->id)
        ->and($invalid)->toBeNull();
});
