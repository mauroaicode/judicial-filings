<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Src\Application\Admin\Process\Jobs\GenerateAdminProcessExportJob;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;
use Src\Domain\Process\Enums\ProcessExportStatus;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessExport;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Role\Models\Role;
use Src\Domain\User\Enums\UserStatus;
use Src\Domain\User\Models\User;

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'email' => 'admin-export@example.com',
        'password' => Hash::make('password1234'),
        'email_verified_at' => now(),
        'state' => UserStatus::ACTIVE,
    ]);

    $adminRole = Role::query()->firstOrCreate(['name' => 'admin', 'guard_name' => 'admin']);
    $this->user->roles()->attach($adminRole->id);
});

it('queues an admin process export with severity_color and filters', function (): void {
    Bus::fake();

    $response = $this->actingAs($this->user)
        ->postJson('/api/admin/processes/export', [
            'severity_color' => 'red',
            'lawyer_role' => 'plaintiff',
            'include_plaintiffs' => true,
            'include_defendants' => false,
            'include_other_subjects' => false,
        ]);

    $response->assertStatus(202);
    $response->assertJsonPath('data.status', 'pending');
    $response->assertJsonPath('data.organization_id', null);
    $response->assertJsonPath('data.filters.scope', 'admin_processes');
    $response->assertJsonPath('data.filters.severity_color', 'red');
    $response->assertJsonPath('data.filters.lawyer_role', 'plaintiff');

    Bus::assertDispatched(GenerateAdminProcessExportJob::class);
});

it('generates excel with semaphore and status columns filtered by severity_color', function (): void {
    $this->freezeTime();
    Storage::fake('local');
    Notification::fake();
    config(['process-export.disk' => 'local', 'process-export.defer_while_sync_active' => false]);

    $org = Organization::factory()->create(['name' => 'Firma Prueba']);

    $redProcess = Process::factory()->create([
        'process_number' => '76001333301320200001111',
        'last_activity_date' => now()->subDays(100),
        'status' => 'activo',
    ]);
    $greenProcess = Process::factory()->create([
        'process_number' => '76001333301320200002222',
        'last_activity_date' => now()->subDays(5),
        'status' => 'activo',
    ]);
    $suspendedProcess = Process::factory()->create([
        'process_number' => '76001333301320200003333',
        'last_activity_date' => now()->subDays(100),
        'status' => 'activo',
    ]);

    $redProcess->organizations()->attach($org->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'lawyer_role' => 'plaintiff',
        'inactivity_alert_level' => 'red',
    ]);
    $greenProcess->organizations()->attach($org->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'lawyer_role' => 'plaintiff',
        'inactivity_alert_level' => 'green',
    ]);
    $suspendedProcess->organizations()->attach($org->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
        'status' => OrganizationProcessStatus::SUSPENDED->value,
        'lawyer_role' => 'plaintiff',
        'inactivity_alert_level' => null,
    ]);

    ProcessSubject::factory()->forProcess($redProcess)->create([
        'subject_type' => ProcessSubject::TYPE_PLAINTIFF,
        'name_or_business_name' => 'JUAN PEREZ',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/admin/processes/export', [
            'organization_id' => $org->id,
            'severity_color' => 'red',
            'include_plaintiffs' => true,
            'include_defendants' => true,
            'include_other_subjects' => false,
        ]);

    $response->assertStatus(202);
    $exportId = $response->json('data.id');

    $export = ProcessExport::query()->findOrFail($exportId);
    expect($export->status)->toBe(ProcessExportStatus::Completed);
    expect($export->row_count)->toBe(1);

    $fullPath = Storage::disk('local')->path((string) $export->file_path);
    $spreadsheet = IOFactory::load($fullPath);
    $sheet = $spreadsheet->getActiveSheet();
    $rows = $sheet->toArray();

    expect($rows[0])->toBe([
        '#',
        'Número de radicado',
        'Organización',
        'Despacho',
        'Clase de proceso',
        'Rol abogado',
        'Semáforo',
        'Estado seguimiento',
        'Estado judicial',
        'Última actuación',
        'Demandante',
        'Demandado',
    ]);

    expect($rows)->toHaveCount(2);
    expect($rows[1][1])->toBe('76001333301320200001111');
    expect($rows[1][2])->toBe('Firma Prueba');
    expect($rows[1][5])->toBe('Demandante');
    expect($rows[1][6])->toBe('Rojo');
    expect($rows[1][7])->toBe('Activo');
    expect($rows[1][8])->toBe('Activo');
    expect($rows[1][10])->toBe('JUAN PEREZ');

    $downloadResponse = $this->actingAs($this->user)
        ->get("/api/admin/processes/exports/{$export->id}/download");

    $downloadResponse->assertStatus(200);
});

it('exports suspended processes with paused semaphore label when filtering severity_color suspended', function (): void {
    $this->freezeTime();
    Storage::fake('local');
    Notification::fake();
    config(['process-export.disk' => 'local', 'process-export.defer_while_sync_active' => false]);

    $org = Organization::factory()->create(['name' => 'Firma Suspendida']);
    $suspended = Process::factory()->create([
        'process_number' => '76001333301320200004444',
        'last_activity_date' => now()->subDays(100),
        'status' => 'activo',
    ]);
    $suspended->organizations()->attach($org->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
        'status' => OrganizationProcessStatus::SUSPENDED->value,
        'lawyer_role' => 'plaintiff',
    ]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/admin/processes/export', [
            'organization_id' => $org->id,
            'severity_color' => 'suspended',
            'include_plaintiffs' => false,
            'include_defendants' => false,
            'include_other_subjects' => false,
        ]);

    $response->assertStatus(202);
    $export = ProcessExport::query()->findOrFail($response->json('data.id'));
    expect($export->row_count)->toBe(1);

    $spreadsheet = IOFactory::load(Storage::disk('local')->path((string) $export->file_path));
    $rows = $spreadsheet->getActiveSheet()->toArray();

    expect($rows[1][6])->toBe('Pausado (Suspendido)');
    expect($rows[1][7])->toBe('Suspendido');
});
