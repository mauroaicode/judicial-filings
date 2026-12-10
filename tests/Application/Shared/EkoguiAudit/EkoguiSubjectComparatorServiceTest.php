<?php

declare(strict_types=1);

use Src\Application\Shared\EkoguiAudit\DTOs\EkoguiInputRowData;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiSubjectComparatorService;

function makeEkoguiRow(array $overrides = []): EkoguiInputRowData
{
    return new EkoguiInputRowData(
        rowNumber: $overrides['rowNumber'] ?? 2,
        ekoguiNumber: $overrides['ekoguiNumber'] ?? '123456',
        radicadoRaw: $overrides['radicadoRaw'] ?? '76001310500820150013100',
        radicado: $overrides['radicado'] ?? '76001310500820150013100',
        isValidRadicado: $overrides['isValidRadicado'] ?? true,
        jurisdiction: 'ORDINARIO LABORAL',
        actionType: 'ORDINARIO LABORAL',
        initialCourt: 'JUZGADO 08 LABORAL DEL CIRCUITO DE CALI',
        entity: $overrides['entity'] ?? 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.',
        entityRole: $overrides['entityRole'] ?? 'DEMANDADO',
        currentCourt: 'JUZGADO 08 LABORAL DEL CIRCUITO DE CALI',
        registrationDate: '2015/09/08',
        counterpartyId: $overrides['counterpartyId'] ?? '38559384',
        counterpartyName: $overrides['counterpartyName'] ?? 'NORELLA GALVIS MENDEZ',
        counterpartyEntity: null,
        counterpartyNaturalPerson: null,
        counterpartyLegalPerson: null,
        expectedPlaintiffs: $overrides['expectedPlaintiffs'] ?? [
            ['name' => 'NORELLA GALVIS MENDEZ', 'identification' => '38559384'],
        ],
        expectedDefendants: $overrides['expectedDefendants'] ?? [
            ['name' => 'EMPRESAS MUNICIPALES DE CALI EICE E.S.P.', 'identification' => null],
        ],
    );
}

it('matches EMCALI alias and counterparty in expected roles', function (): void {
    $comparator = new EkoguiSubjectComparatorService;
    $row = makeEkoguiRow();

    $result = $comparator->compare($row, [
        ['subject_type' => 'Demandante', 'name_or_business_name' => 'GALVIS MENDEZ NORELLA', 'identification' => null],
        ['subject_type' => 'Demandado', 'name_or_business_name' => 'EMCALI E.I.C.E. E.S.P.', 'identification' => '890399003'],
    ]);

    expect($result['verdict'])->toBe(EkoguiSubjectComparatorService::VERDICT_MATCH)
        ->and($result['entity_match'])->toBe('SI')
        ->and($result['counterparties_matched'])->toBe(1)
        ->and($result['counterparties_total'])->toBe(1);
});

it('returns partial match when entity matches but counterparty differs', function (): void {
    $comparator = new EkoguiSubjectComparatorService;
    $row = makeEkoguiRow();

    $result = $comparator->compare($row, [
        ['subject_type' => 'Demandante', 'name_or_business_name' => 'OTRA PERSONA COMPLETAMENTE DISTINTA', 'identification' => '99999999'],
        ['subject_type' => 'Demandado', 'name_or_business_name' => 'EMPRESAS MUNICIPALES DE CALI', 'identification' => null],
    ]);

    expect($result['verdict'])->toBe(EkoguiSubjectComparatorService::VERDICT_PARTIAL)
        ->and($result['entity_match'])->toBe('SI')
        ->and($result['counterparties_matched'])->toBe(0);
});

it('returns mismatch when neither entity nor counterparties match', function (): void {
    $comparator = new EkoguiSubjectComparatorService;
    $row = makeEkoguiRow();

    $result = $comparator->compare($row, [
        ['subject_type' => 'Demandante', 'name_or_business_name' => 'PEDRO PEREZ', 'identification' => null],
        ['subject_type' => 'Demandado', 'name_or_business_name' => 'EMPRESA DESCONOCIDA SAS', 'identification' => null],
    ]);

    expect($result['verdict'])->toBe(EkoguiSubjectComparatorService::VERDICT_MISMATCH)
        ->and($result['entity_match'])->toBe('NO')
        ->and($result['counterparties_matched'])->toBe(0);
});

it('falls back to list summary when subjects endpoint returns empty', function (): void {
    $comparator = new EkoguiSubjectComparatorService;
    $row = makeEkoguiRow();

    $result = $comparator->compare(
        $row,
        [],
        'Demandante: NORELLA GALVIS MENDEZ | Demandado: EMCALI EICE ESP',
    );

    expect($result['verdict'])->toBe(EkoguiSubjectComparatorService::VERDICT_MATCH)
        ->and($result['entity_match'])->toBe('SI');
});

it('returns no rama subjects when both subjects list and summary are empty', function (): void {
    $comparator = new EkoguiSubjectComparatorService;
    $row = makeEkoguiRow();

    $result = $comparator->compare($row, [], null);

    expect($result['verdict'])->toBe(EkoguiSubjectComparatorService::VERDICT_NO_RAMA_SUBJECTS);
});
