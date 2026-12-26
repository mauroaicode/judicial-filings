<?php

declare(strict_types=1);

use Src\Domain\Process\Services\GroupProcessActionsService;

function groupProcessActionsPairingRow(array $overrides): array
{
    return array_merge([
        'process_action_id' => uniqid('act_', true),
        'process_number' => '15322310300120250004200',
        'action' => '',
        'action_text' => '',
        'annotation' => '',
        'cons_action' => 1,
        'registration_date_iso' => '2026-10-30',
        'action_date_iso' => '2026-10-30',
    ], $overrides);
}

it('pairs fijacion estado with an auto on the same day', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-1',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 10,
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-1',
        'action' => 'Auto Niega Control De Legalidad',
        'action_text' => 'Auto Niega Control De Legalidad',
        'cons_action' => 11,
    ]);

    $result = app(GroupProcessActionsService::class)->handle(collect([$fijacion, $auto]));

    expect($result[0]['notified_action_id'])->toBe('auto-1')
        ->and($result[1]['fijacion_action_id'])->toBe('fij-1');
});

it('does not pair an auto with a fijacion from another month', function (): void {
    $oldFijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-nov',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 8,
        'registration_date_iso' => '2025-11-12',
        'action_date_iso' => '2025-11-12',
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-oct',
        'action' => 'Auto No Repone Concede Queja',
        'action_text' => 'Auto No Repone Concede Queja',
        'cons_action' => 12,
        'registration_date_iso' => '2026-10-30',
        'action_date_iso' => '2026-10-30',
    ]);

    $result = app(GroupProcessActionsService::class)->handle(collect([$oldFijacion, $auto]));

    expect($result[0])->not->toHaveKey('notified_action_id')
        ->and($result[1])->not->toHaveKey('fijacion_action_id');
});

it('lets a leftover same-day auto stay unpaired instead of claiming an old fijacion', function (): void {
    $oldFijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-nov',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 5,
        'registration_date_iso' => '2025-11-12',
        'action_date_iso' => '2025-11-12',
    ]);
    $todayFijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-today',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 20,
    ]);
    $autoNiega = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-niega',
        'action' => 'Auto Niega Control De Legalidad',
        'action_text' => 'Auto Niega Control De Legalidad',
        'cons_action' => 21,
    ]);
    $autoQueja = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-queja',
        'action' => 'Auto No Repone Concede Queja',
        'action_text' => 'Auto No Repone Concede Queja',
        'cons_action' => 22,
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$oldFijacion, $todayFijacion, $autoNiega, $autoQueja]))
        ->keyBy('process_action_id');

    expect($result['fij-today']['notified_action_id'])->toBe('auto-niega')
        ->and($result['auto-niega']['fijacion_action_id'])->toBe('fij-today')
        ->and($result['auto-queja']['fijacion_action_id'])->toBe('fij-today')
        ->and($result['fij-today']['notified_action_ids'])->toEqualCanonicalizing(['auto-niega', 'auto-queja'])
        ->and($result['fij-nov'])->not->toHaveKey('notified_action_id')
        ->and($result['fij-nov'])->not->toHaveKey('notified_action_ids');
});

it('attaches every same-day auto to the fijacion so one estado covers several decisions', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-1',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 1,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);
    $autoMandamiento = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-3926',
        'action' => 'Auto Libra Mandamiento de Pago (auto Interlocutorio N 3926)',
        'action_text' => 'Auto Libra Mandamiento de Pago (auto Interlocutorio N 3926)',
        'cons_action' => 2,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);
    $autoMedida = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-3927',
        'action' => 'Auto Decreta Medida Cautelar (auto Interlocutorio N 3927)',
        'action_text' => 'Auto Decreta Medida Cautelar (auto Interlocutorio N 3927)',
        'cons_action' => 3,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$autoMedida, $autoMandamiento, $fijacion]))
        ->keyBy('process_action_id');

    expect($result['auto-3926']['fijacion_action_id'])->toBe('fij-1')
        ->and($result['auto-3927']['fijacion_action_id'])->toBe('fij-1')
        ->and($result['fij-1']['notified_action_ids'])->toEqualCanonicalizing(['auto-3926', 'auto-3927']);
});

it('expands one same-day fijacion and two autos into two consolidado rows', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-1',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 1,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);
    $autoMandamiento = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-3926',
        'action' => 'Auto Libra Mandamiento de Pago (auto Interlocutorio N 3926)',
        'action_text' => 'Auto Libra Mandamiento de Pago (auto Interlocutorio N 3926)',
        'cons_action' => 2,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);
    $autoMedida = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-3927',
        'action' => 'Auto Decreta Medida Cautelar (auto Interlocutorio N 3927)',
        'action_text' => 'Auto Decreta Medida Cautelar (auto Interlocutorio N 3927)',
        'cons_action' => 3,
        'registration_date_iso' => '2026-11-13',
        'action_date_iso' => '2026-11-13',
    ]);

    $rows = app(GroupProcessActionsService::class)
        ->handleForConsolidado(collect([$autoMedida, $autoMandamiento, $fijacion]));

    expect($rows)->toHaveCount(2)
        ->and($rows->every(fn (array $row): bool => ($row['is_merged'] ?? false) === true))->toBeTrue()
        ->and($rows->pluck('linked_action_text')->implode(' | '))->toContain('Mandamiento')
        ->and($rows->pluck('linked_action_text')->implode(' | '))->toContain('Medida Cautelar')
        ->and($rows->contains('process_action_id', 'fij-1'))->toBeTrue()
        ->and($rows->contains(fn (array $row): bool => ($row['process_action_id'] ?? null) === 'auto-3926'
            || ($row['notified_action_id'] ?? null) === 'auto-3926'))->toBeTrue()
        ->and($rows->contains(fn (array $row): bool => ($row['process_action_id'] ?? null) === 'auto-3927'
            || ($row['notified_action_id'] ?? null) === 'auto-3927'))->toBeTrue();
});

it('merges a leftover consolidado auto with a same-day fijacion only present in context', function (): void {
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-solo',
        'action' => 'Auto Fija Fecha y Hora de Audiencia',
        'action_text' => 'Auto Fija Fecha y Hora de Audiencia',
        'cons_action' => 25,
        'registration_date_iso' => '2026-11-18',
        'action_date_iso' => '2026-11-18',
    ]);
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-ayer',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'cons_action' => 24,
        'registration_date_iso' => '2026-11-18',
        'action_date_iso' => '2026-11-18',
    ]);

    $rows = app(GroupProcessActionsService::class)
        ->handleForConsolidado(collect([$auto]), collect([$fijacion]));

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['is_merged'])->toBeTrue()
        ->and($rows->first()['linked_action_text'])->toContain('Auto Fija Fecha')
        ->and($rows->first()['notified_action_id'])->toBe('auto-solo');
});

it('keeps consolidado json rows that have no process_action_id even if sibling context exists', function (): void {
    $notification = groupProcessActionsPairingRow([
        'process_action_id' => null,
        'action' => 'Notificación',
        'action_text' => 'Notificación',
        'process_number' => '76001310300120140006600',
        'registration_date' => '17 de septiembre de 2026',
        'action_date' => '17 de septiembre de 2026',
        'term_start_date' => '18 de septiembre de 2026',
        'term_end_date' => '18 de septiembre de 2026',
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => null,
        'action' => 'Auto',
        'action_text' => 'Auto',
        'process_number' => '76001333301720240024700',
        'registration_date' => '17 de septiembre de 2026',
        'action_date' => '17 de septiembre de 2026',
        'term_start_date' => '18/09/2026',
        'term_end_date' => '18/09/2026',
    ]);
    $contextFijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-db',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'process_number' => '76001333301720240024700',
        'registration_date_iso' => '2026-09-17',
        'action_date_iso' => '2026-09-17',
    ]);

    $rows = app(GroupProcessActionsService::class)
        ->handleForConsolidado(collect([$notification, $auto]), collect([$contextFijacion]));

    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->pluck('process_number')->all())->toEqualCanonicalizing([
            '76001310300120140006600',
            '76001333301720240024700',
        ]);
});

it('pairs using spanish formatted dates from consolidado rows', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-es',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'registration_date_iso' => null,
        'action_date_iso' => null,
        'registration_date' => '30 de octubre de 2026',
        'action_date' => '30 de octubre de 2026',
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-es',
        'action' => 'Auto Niega Control De Legalidad',
        'action_text' => 'Auto Niega Control De Legalidad',
        'registration_date_iso' => null,
        'action_date_iso' => null,
        'registration_date' => '30 de octubre de 2026',
        'action_date' => '30 de octubre de 2026',
    ]);

    $result = app(GroupProcessActionsService::class)->handle(collect([$fijacion, $auto]));

    expect($result[0]['notified_action_id'])->toBe('auto-es');
});

it('does not pair when spanish dates belong to different days', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-es',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'registration_date_iso' => null,
        'action_date_iso' => null,
        'registration_date' => '12 de noviembre de 2025',
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-es',
        'action' => 'Auto Niega Control De Legalidad',
        'action_text' => 'Auto Niega Control De Legalidad',
        'registration_date_iso' => null,
        'action_date_iso' => null,
        'registration_date' => '30 de octubre de 2026',
    ]);

    $result = app(GroupProcessActionsService::class)->handle(collect([$fijacion, $auto]));

    expect($result[0])->not->toHaveKey('notified_action_id')
        ->and($result[1])->not->toHaveKey('fijacion_action_id');
});

it('prefers the auto whose text appears in the fijacion annotation', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-1',
        'action' => 'Fijación Estado',
        'action_text' => 'Fijación Estado',
        'annotation' => 'Se notifica Auto No Repone Concede Queja',
        'cons_action' => 10,
    ]);
    $autoNiega = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-niega',
        'action' => 'Auto Niega Control De Legalidad',
        'action_text' => 'Auto Niega Control De Legalidad',
        'cons_action' => 11,
    ]);
    $autoQueja = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-queja',
        'action' => 'Auto No Repone Concede Queja',
        'action_text' => 'Auto No Repone Concede Queja',
        'cons_action' => 12,
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$fijacion, $autoNiega, $autoQueja]))
        ->keyBy('process_action_id');

    expect($result['fij-1']['notified_action_id'])->toBe('auto-queja')
        ->and($result['auto-queja']['fijacion_action_id'])->toBe('fij-1')
        ->and($result['auto-niega']['fijacion_action_id'])->toBe('fij-1');
});

it('pairs notificacion por edicto with same-day sentencia instead of an older auto', function (): void {
    $oldAuto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-old',
        'action' => 'Auto resuelve renuncia poder',
        'action_text' => 'Auto resuelve renuncia poder',
        'cons_action' => 15,
        'registration_date_iso' => '2026-09-20',
        'action_date_iso' => '2026-09-20',
    ]);
    $edicto = groupProcessActionsPairingRow([
        'process_action_id' => 'edicto-1',
        'action' => 'Notificación por Edicto',
        'action_text' => 'Notificación por Edicto',
        'cons_action' => 21,
        'registration_date_iso' => '2026-10-13',
        'action_date_iso' => '2026-10-13',
    ]);
    $sentencia = groupProcessActionsPairingRow([
        'process_action_id' => 'sentencia-1',
        'action' => 'Sentencia 2da. instancia confirmada',
        'action_text' => 'Sentencia 2da. instancia confirmada',
        'cons_action' => 20,
        'registration_date_iso' => '2026-10-13',
        'action_date_iso' => '2026-10-13',
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$edicto, $sentencia, $oldAuto]))
        ->keyBy('process_action_id');

    expect($result['edicto-1']['notified_action_id'])->toBe('sentencia-1')
        ->and($result['sentencia-1']['fijacion_action_id'])->toBe('edicto-1')
        ->and($result['auto-old'])->not->toHaveKey('fijacion_action_id');
});

it('does not treat Auto Fijacion de Litigio as a fijacion during estrados hearing notifications', function (): void {
    $radicado = '76001310500520240052900';
    $rows = collect([
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-25',
            'process_number' => $radicado,
            'action' => 'Auto resuelve concesión recurso apelación',
            'action_text' => 'Auto resuelve concesión recurso apelación',
            'cons_action' => 25,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-24',
            'process_number' => $radicado,
            'action' => 'Sentencia de Primera Instancia',
            'action_text' => 'Sentencia de Primera Instancia',
            'cons_action' => 24,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-23',
            'process_number' => $radicado,
            'action' => 'Auto que declara cerrado el debate probatorio',
            'action_text' => 'Auto que declara cerrado el debate probatorio',
            'cons_action' => 23,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-22',
            'process_number' => $radicado,
            'action' => 'Auto Decreta Pruebas',
            'action_text' => 'Auto Decreta Pruebas',
            'cons_action' => 22,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-21',
            'process_number' => $radicado,
            'action' => 'Auto Fijacion de Litigio',
            'action_text' => 'Auto Fijacion de Litigio',
            'cons_action' => 21,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
        groupProcessActionsPairingRow([
            'process_action_id' => 'act-20',
            'process_number' => $radicado,
            'action' => 'No Conciliada (Fracasado intento)',
            'action_text' => 'No Conciliada (Fracasado intento)',
            'cons_action' => 20,
            'registration_date_iso' => '2026-11-19',
            'action_date_iso' => '2026-07-30',
        ]),
    ]);

    $consolidado = app(GroupProcessActionsService::class)->handleForConsolidado($rows);

    expect($consolidado)->toHaveCount(6)
        ->and($consolidado->every(fn (array $row): bool => empty($row['is_merged'])))->toBeTrue();
});

it('pairs fijacion estado with non-auto decisions such as Tener por no notificado', function (): void {
    $radicado = '76520318400320260039500';
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-5',
        'process_number' => $radicado,
        'action' => 'Fijacion estado',
        'action_text' => 'Fijacion estado',
        'cons_action' => 5,
        'registration_date_iso' => '2026-11-23',
        'action_date_iso' => '2026-11-23',
    ]);
    $decision = groupProcessActionsPairingRow([
        'process_action_id' => 'act-4',
        'process_number' => $radicado,
        'action' => 'Tener por no notificado',
        'action_text' => 'Tener por no notificado',
        'cons_action' => 4,
        'registration_date_iso' => '2026-11-23',
        'action_date_iso' => '2026-11-23',
    ]);

    $rows = app(GroupProcessActionsService::class)->handleForConsolidado(collect([$fijacion, $decision]));

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['is_merged'])->toBeTrue()
        ->and($rows->first()['notified_action_id'])->toBe('act-4')
        ->and($rows->first()['linked_action_text'])->toBe('Tener por no notificado');
});

it('pairs uppercase accented PUBLICACIÓN ESTADO with same-day decisions', function (): void {
    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'pub-1',
        'action' => 'PUBLICACIÓN ESTADO',
        'action_text' => 'PUBLICACIÓN ESTADO',
        'cons_action' => 10,
    ]);
    $decision = groupProcessActionsPairingRow([
        'process_action_id' => 'dec-1',
        'action' => 'Sentencia de Primera Instancia',
        'action_text' => 'Sentencia de Primera Instancia',
        'cons_action' => 9,
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$fijacion, $decision]))
        ->keyBy('process_action_id');

    expect($result['pub-1']['notified_action_id'])->toBe('dec-1')
        ->and($result['dec-1']['fijacion_action_id'])->toBe('pub-1');
});

it('does not treat administrative notification or desfijacion titles as fijacion estado', function (): void {
    $adminAction = groupProcessActionsPairingRow([
        'process_action_id' => 'admin-1',
        'action' => 'A Notificaciones y Comunicaciones',
        'action_text' => 'A Notificaciones y Comunicaciones',
        'cons_action' => 10,
    ]);
    $desfijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'desfij-1',
        'action' => 'Desfijación edicto',
        'action_text' => 'Desfijación edicto',
        'cons_action' => 11,
    ]);
    $auto = groupProcessActionsPairingRow([
        'process_action_id' => 'auto-1',
        'action' => 'Auto Admite Demanda',
        'action_text' => 'Auto Admite Demanda',
        'cons_action' => 12,
    ]);

    $result = app(GroupProcessActionsService::class)
        ->handle(collect([$adminAction, $desfijacion, $auto]))
        ->keyBy('process_action_id');

    expect($result['auto-1'])->not->toHaveKey('fijacion_action_id')
        ->and($result['admin-1'])->not->toHaveKey('notified_action_id')
        ->and($result['desfij-1'])->not->toHaveKey('notified_action_id');
});

it('tags linked_action_type as sentencia and fijacion_type as edicto or estado in consolidado rows', function (): void {
    $edicto = groupProcessActionsPairingRow([
        'process_action_id' => 'ed-1',
        'process_number' => '76001310501520210030501',
        'action' => 'Notificación por Edicto',
        'action_text' => 'Notificación por Edicto',
        'cons_action' => 30,
        'registration_date_iso' => '2026-12-09',
    ]);
    $sentenciaEdicto = groupProcessActionsPairingRow([
        'process_action_id' => 'sent-1',
        'process_number' => '76001310501520210030501',
        'action' => 'Sentencia 2da. instancia confirmada',
        'action_text' => 'Sentencia 2da. instancia confirmada',
        'cons_action' => 29,
        'registration_date_iso' => '2026-12-09',
    ]);

    $estado = groupProcessActionsPairingRow([
        'process_action_id' => 'est-1',
        'process_number' => '76001311000620220041301',
        'action' => 'Fijacion Estado',
        'action_text' => 'Fijacion Estado',
        'cons_action' => 45,
        'registration_date_iso' => '2026-12-16',
    ]);
    $sentenciaEstado = groupProcessActionsPairingRow([
        'process_action_id' => 'sent-2',
        'process_number' => '76001311000620220041301',
        'action' => 'Sentencia',
        'action_text' => 'Sentencia',
        'cons_action' => 44,
        'registration_date_iso' => '2026-12-16',
    ]);

    $rows = app(GroupProcessActionsService::class)
        ->handleForConsolidado(collect([$edicto, $sentenciaEdicto, $estado, $sentenciaEstado]))
        ->keyBy('process_number');

    expect($rows['76001310501520210030501']['linked_action_type'])->toBe('sentencia')
        ->and($rows['76001310501520210030501']['fijacion_type'])->toBe('edicto')
        ->and($rows['76001311000620220041301']['linked_action_type'])->toBe('sentencia')
        ->and($rows['76001311000620220041301']['fijacion_type'])->toBe('estado');
});

it('keeps Auto mentioning sentencia as auto type and pairs Termina proceso por transacción', function (): void {
    expect(GroupProcessActionsService::resolveLinkedDecisionType('Auto concede apelación sentencia'))->toBe('auto')
        ->and(GroupProcessActionsService::resolveLinkedDecisionType('Auto admite apelación de Sentencia'))->toBe('auto')
        ->and(GroupProcessActionsService::resolveLinkedDecisionType('Sentencia de Primera Instancia'))->toBe('sentencia')
        ->and(GroupProcessActionsService::resolveLinkedDecisionType('Fallo de tutela'))->toBe('sentencia');

    $fijacion = groupProcessActionsPairingRow([
        'process_action_id' => 'fij-tx',
        'action' => 'Fijacion estado',
        'action_text' => 'Fijacion estado',
        'cons_action' => 12,
    ]);
    $decision = groupProcessActionsPairingRow([
        'process_action_id' => 'dec-tx',
        'action' => 'Termina proceso por transacción',
        'action_text' => 'Termina proceso por transacción',
        'cons_action' => 11,
    ]);

    $rows = app(GroupProcessActionsService::class)->handleForConsolidado(collect([$fijacion, $decision]));

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['is_merged'])->toBeTrue()
        ->and($rows->first()['linked_action_type'])->toBe('auto')
        ->and($rows->first()['fijacion_type'])->toBe('estado')
        ->and($rows->first()['linked_action_text'])->toBe('Termina proceso por transacción');
});
