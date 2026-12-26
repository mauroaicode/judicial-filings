<?php

declare(strict_types=1);

use Src\Application\Shared\CourtDirectory\Services\ResolveProcessCourtDirectoryService;
use Src\Domain\CourtDirectory\Models\CourtDirectoryEntry;
use Src\Domain\Process\Models\Process;

beforeEach(function (): void {
    $this->service = app(ResolveProcessCourtDirectoryService::class);
});

it('resolves all configured Cali execution courts over the origin radicado desk code', function (string $courtName, string $expectedDeskCode): void {
    CourtDirectoryEntry::query()->where('desk_code', $expectedDeskCode)->delete();

    $process = Process::factory()->create([
        'process_number' => '76001400301520200012300',
        'court' => $courtName,
    ]);

    CourtDirectoryEntry::factory()->create([
        'email' => "override-{$expectedDeskCode}@cendoj.ramajudicial.gov.co",
        'name' => $courtName,
        'desk_code' => $expectedDeskCode,
        'city' => 'Cali',
        'is_active' => true,
    ]);

    $result = $this->service->handle($process);

    expect($result['desk_code'])->toBe($expectedDeskCode)
        ->and($result['entries'])->toHaveCount(1)
        ->and($result['entries'][0]['email'])->toBe("override-{$expectedDeskCode}@cendoj.ramajudicial.gov.co");
})->with([
    ['JUZGADO 001 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303001'],
    ['JUZGADO 002 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303002'],
    ['Juzgado 002 Civil Municipal de Ejecucion de Sentencias de Cali (valle del Cauca)', '760014303002'],
    ['JUZGADO 003 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303003'],
    ['JUZGADO 004 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303004'],
    ['JUZGADO 005 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303005'],
    ['JUZGADO 006 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303006'],
    ['JUZGADO 007 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303007'],
    ['JUZGADO 008 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303008'],
    ['JUZGADO 009 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303009'],
    ['JUZGADO 010 CIVIL MUNICIPAL DE EJECUCIÓN DE SENTENCIAS DE CALI', '760014303010'],
    ['JUZGADO 001 CIVIL DEL CIRCUITO DE EJECUCIÓN DE SENTENCIAS DE CALI', '760013403001'],
    ['JUZGADO 002 CIVIL DEL CIRCUITO DE EJECUCIÓN DE SENTENCIAS DE CALI', '760013403002'],
    ['JUZGADO 702 DE EJECUCIÓN CIVIL DEL CIRCUITO DE CALI', '760013403002'],
    ['JUZGADO 003 CIVIL DEL CIRCUITO DE EJECUCIÓN DE SENTENCIAS DE CALI', '760013403003'],
]);

it('falls back to the first 12 digits of process_number when court has no override', function (): void {
    CourtDirectoryEntry::query()->where('desk_code', '760014003099')->delete();

    $process = Process::factory()->create([
        'process_number' => '76001400309920240000100',
        'court' => 'JUZGADO 099 CIVIL MUNICIPAL DE CALI',
    ]);

    CourtDirectoryEntry::factory()->create([
        'email' => 'j99cmcali@cendoj.ramajudicial.gov.co',
        'name' => 'Juzgado 99 Civil Municipal - Valle del Cauca - Cali',
        'desk_code' => '760014003099',
        'city' => 'Cali',
        'is_active' => true,
    ]);

    $result = $this->service->handle($process);

    expect($result['desk_code'])->toBe('760014003099')
        ->and($result['entries'])->toHaveCount(1)
        ->and($result['entries'][0]['email'])->toBe('j99cmcali@cendoj.ramajudicial.gov.co');
});
