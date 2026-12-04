<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Src\Application\AppUser\Process\Jobs\GenerateAppUserProcessExportJob;
use Src\Application\AppUser\Process\Notifications\AppUserProcessExportFinishedNotification;
use Src\Application\AppUser\Process\Services\NotifyAppUserProcessExportFinishedService;
use Src\Application\AppUser\Process\Support\AppUserProcessExportActionQueryService;
use Src\Application\AppUser\Process\Support\AppUserProcessExportQueryService;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\JudicialSync\Enums\JudicialSyncRunStatus;
use Src\Domain\JudicialSync\Models\JudicialSyncRun;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;
use Src\Domain\OrganizationProcess\Models\OrganizationProcess;
use Src\Domain\Process\Enums\ProcessExportStatus;
use Src\Domain\Process\Enums\ProcessLawyerRole;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessAction;
use Src\Domain\Process\Models\ProcessExport;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Shared\Enums\SeverityColor;

beforeEach(function (): void {
    config()->set('process-export.app_user_defer_while_sync_active', false);
    config()->set('process-export.disk', 'local');
    config()->set('process-export.app_user_queue', 'exports-app-user');
    Storage::fake('local');

    $this->organization = Organization::factory()->create(['name' => 'Bufete AppUser Export']);
    $this->appUser = AppUser::factory()->create();
    $this->appUser->organizations()->attach($this->organization->id, ['is_owner' => true]);
    $this->actingAs($this->appUser, 'sanctum');
});

it('queues an export job on the dedicated app_user queue and returns 202', function (): void {
    Queue::fake();

    $response = $this->postJson('/api/app-user/processes/export', [
        'severity_color' => 'red',
        'lawyer_role' => 'plaintiff',
        'include_actions' => true,
        'actions_from' => '2026-01-01',
        'actions_to' => '2026-12-31',
    ]);

    $response->assertStatus(202)
        ->assertJsonPath('export.status', ProcessExportStatus::Pending->value)
        ->assertJsonPath('export.organization_id', $this->organization->id)
        ->assertJsonPath('export.filters.scope', 'app_user_processes')
        ->assertJsonPath('export.filters.severity_color', 'red')
        ->assertJsonPath('export.filters.include_actions', false)
        ->assertJsonPath('export.filters.actions_from', null)
        ->assertJsonPath('export.filters.actions_to', null)
        ->assertJsonPath('export.downloadable', false);

    Queue::assertPushedOn('exports-app-user', GenerateAppUserProcessExportJob::class);
});

it('generates an excel workbook respecting semaphore, status and subjects, without actuaciones', function (): void {
    Notification::fake();

    // Red active plaintiff process (matches)
    $redProcess = Process::factory()->create([
        'process_number' => '11001400300120260010100',
        'court' => 'JUZGADO 001 CIVIL',
        'process_class' => 'EJECUTIVO',
        'last_activity_date' => Carbon::now()->subDays(120),
    ]);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $redProcess->id,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'is_active' => true,
        'lawyer_role' => ProcessLawyerRole::PLAINTIFF->value,
        'inactivity_alert_level' => SeverityColor::RED->value,
    ]);
    $plaintiff = ProcessSubject::factory()->create([
        'subject_type' => ProcessSubject::TYPE_PLAINTIFF,
        'name_or_business_name' => 'BANCO ALFA S.A.',
    ]);
    $defendant = ProcessSubject::factory()->create([
        'subject_type' => ProcessSubject::TYPE_DEFENDANT,
        'name_or_business_name' => 'CARLOS PEREZ',
    ]);
    $redProcess->subjects()->attach([$plaintiff->id, $defendant->id]);
    // Green active process (should NOT match severity_color=red)
    $greenProcess = Process::factory()->create([
        'process_number' => '11001400300120260010200',
        'last_activity_date' => Carbon::now()->subDays(5),
    ]);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $greenProcess->id,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'is_active' => true,
        'lawyer_role' => ProcessLawyerRole::PLAINTIFF->value,
        'inactivity_alert_level' => SeverityColor::GREEN->value,
    ]);

    // Suspended process with stale red level (should NOT match severity_color=red)
    $suspendedProcess = Process::factory()->create([
        'process_number' => '11001400300120260010300',
        'last_activity_date' => Carbon::now()->subDays(180),
    ]);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $suspendedProcess->id,
        'status' => OrganizationProcessStatus::SUSPENDED->value,
        'is_active' => true,
        'lawyer_role' => ProcessLawyerRole::PLAINTIFF->value,
        'inactivity_alert_level' => SeverityColor::RED->value,
    ]);

    Queue::fake();

    $createResponse = $this->postJson('/api/app-user/processes/export', [
        'severity_color' => 'red',
        'include_plaintiffs' => true,
        'include_defendants' => true,
        'include_other_subjects' => false,
        'include_actions' => true,
        'actions_from' => '2026-01-01',
        'actions_to' => '2026-12-31',
    ])->assertStatus(202);

    $exportId = $createResponse->json('export.id');

    $job = new GenerateAppUserProcessExportJob($exportId);
    $job->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    /** @var ProcessExport $export */
    $export = ProcessExport::query()->findOrFail($exportId);
    expect($export->status)->toBe(ProcessExportStatus::Completed);
    expect($export->row_count)->toBe(1);
    expect($export->action_row_count)->toBe(0);
    expect(Storage::disk('local')->exists((string) $export->file_path))->toBeTrue();

    $spreadsheet = IOFactory::load(Storage::disk('local')->path((string) $export->file_path));
    expect($spreadsheet->getSheetNames())->toBe(['Procesos']);

    $processesRows = $spreadsheet->getSheetByName('Procesos')?->toArray();
    expect($processesRows)->toHaveCount(2);
    expect($processesRows[0])->toBe([
        '#',
        'Número de radicado',
        'Despacho',
        'Clase de proceso',
        'Rol abogado',
        'Semáforo',
        'Estado',
        'Última actuación',
        'Demandante',
        'Demandado',
    ]);
    expect($processesRows[1][1])->toBe('11001400300120260010100');
    expect($processesRows[1][4])->toBe('Demandante');
    expect($processesRows[1][5])->toBe('Rojo');
    expect($processesRows[1][6])->toBe('Activo');
    expect($processesRows[1][8])->toBe('BANCO ALFA S.A.');
    expect($processesRows[1][9])->toBe('CARLOS PEREZ');

    Notification::assertSentTo($this->appUser, AppUserProcessExportFinishedNotification::class);

    // Show, history, and download work for the same organization
    $this->getJson("/api/app-user/processes/exports/{$exportId}")
        ->assertOk()
        ->assertJsonPath('export.status', ProcessExportStatus::Completed->value)
        ->assertJsonPath('export.downloadable', true);

    $this->getJson('/api/app-user/processes/exports')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $exportId);

    $this->get("/api/app-user/processes/exports/{$exportId}/download")
        ->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('can rerun an existing export and isolates exports across organizations', function (): void {
    Queue::fake();

    $ownExport = ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'requested_by' => $this->appUser->id,
        'status' => ProcessExportStatus::Completed,
        'filters' => [
            'scope' => 'app_user_processes',
            'severity_color' => 'yellow',
            'include_actions' => false,
        ],
    ]);

    $otherOrg = Organization::factory()->create();
    $otherExport = ProcessExport::factory()->create([
        'organization_id' => $otherOrg->id,
        'status' => ProcessExportStatus::Completed,
        'filters' => ['scope' => 'app_user_processes'],
    ]);

    // Admin export for the same org should not leak into app_user history
    ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'status' => ProcessExportStatus::Completed,
        'filters' => ['status' => 'active'],
    ]);

    $this->getJson('/api/app-user/processes/exports')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownExport->id);

    $this->getJson("/api/app-user/processes/exports/{$otherExport->id}")->assertNotFound();
    $this->postJson("/api/app-user/processes/exports/{$otherExport->id}/rerun")->assertNotFound();
    $this->get("/api/app-user/processes/exports/{$otherExport->id}/download")->assertNotFound();

    $this->postJson("/api/app-user/processes/exports/{$ownExport->id}/rerun")
        ->assertStatus(202)
        ->assertJsonPath('export.filters.severity_color', 'yellow');

    Queue::assertPushedOn('exports-app-user', GenerateAppUserProcessExportJob::class);
});

it('ignores stored include_actions flags and never generates an actuaciones sheet', function (): void {
    Notification::fake();

    $process = Process::factory()->create(['process_number' => '11001400300120260020100']);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $process->id,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'is_active' => true,
    ]);
    ProcessAction::factory()->count(2)->create(['process_id' => $process->id]);

    $export = ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'requested_by' => $this->appUser->id,
        'status' => ProcessExportStatus::Pending,
        'filters' => [
            'scope' => 'app_user_processes',
            'include_actions' => true,
        ],
    ]);

    (new GenerateAppUserProcessExportJob($export->id))->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    $export->refresh();
    expect($export->status)->toBe(ProcessExportStatus::Completed);
    expect($export->action_row_count)->toBe(0);

    $spreadsheet = IOFactory::load(Storage::disk('local')->path((string) $export->file_path));
    expect($spreadsheet->getSheetNames())->toBe(['Procesos']);
});

it('runs app_user exports during an active daily sync by default and defers only when explicitly enabled', function (): void {
    Notification::fake();
    Queue::fake();

    JudicialSyncRun::query()->create([
        'sync_date' => now()->toDateString(),
        'status' => JudicialSyncRunStatus::BatchPending,
        'started_at' => now(),
    ]);

    // Default behavior: runs immediately without blocking the user for 2 hours
    config()->set('process-export.app_user_defer_while_sync_active', false);
    $immediateExport = ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'requested_by' => $this->appUser->id,
        'status' => ProcessExportStatus::Pending,
        'filters' => [
            'scope' => 'app_user_processes',
            'format' => 'pdf',
        ],
    ]);

    (new GenerateAppUserProcessExportJob($immediateExport->id))->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    expect($immediateExport->fresh()->status)->toBe(ProcessExportStatus::Completed);

    // Emergency brake enabled via env/config: defers while sync is active
    config()->set('process-export.app_user_defer_while_sync_active', true);
    $deferredExport = ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'requested_by' => $this->appUser->id,
        'status' => ProcessExportStatus::Pending,
        'filters' => ['scope' => 'app_user_processes'],
    ]);

    (new GenerateAppUserProcessExportJob($deferredExport->id))->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    expect($deferredExport->fresh()->status)->toBe(ProcessExportStatus::Pending);
    Queue::assertPushedOn('exports-app-user', GenerateAppUserProcessExportJob::class, function (GenerateAppUserProcessExportJob $job) use ($deferredExport): bool {
        return $job->processExportId === $deferredExport->id && $job->syncDeferCount === 1;
    });
});

it('queues a pdf export on the dedicated app_user queue and rejects invalid formats', function (): void {
    Queue::fake();

    $this->postJson('/api/app-user/processes/export', [
        'format' => 'csv',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['format']);

    $response = $this->postJson('/api/app-user/processes/export', [
        'format' => 'pdf',
        'status' => OrganizationProcessStatus::INACTIVE->value,
    ]);

    $response->assertStatus(202)
        ->assertJsonPath('export.format', 'pdf')
        ->assertJsonPath('export.filters.format', 'pdf')
        ->assertJsonPath('export.filters.status', OrganizationProcessStatus::INACTIVE->value)
        ->assertJsonPath('export.status', ProcessExportStatus::Pending->value);

    Queue::assertPushedOn('exports-app-user', GenerateAppUserProcessExportJob::class);
});

it('generates a filtered processes list pdf, notifies the user, supports rerun, and downloads as pdf', function (): void {
    Notification::fake();

    $inactiveProcess = Process::factory()->create([
        'process_number' => '11001400300120260030100',
        'court' => 'JUZGADO 005 CIVIL MUNICIPAL',
        'process_class' => 'EJECUTIVO',
        'last_activity_date' => Carbon::now()->subDays(90),
    ]);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $inactiveProcess->id,
        'status' => OrganizationProcessStatus::INACTIVE->value,
        'is_active' => false,
        'lawyer_role' => ProcessLawyerRole::DEFENDANT->value,
    ]);
    $plaintiff = ProcessSubject::factory()->create([
        'subject_type' => ProcessSubject::TYPE_PLAINTIFF,
        'name_or_business_name' => 'FINANCIERA BETA S.A.',
    ]);
    $inactiveProcess->subjects()->attach($plaintiff->id);

    // Active process (should NOT match status=inactive)
    $activeProcess = Process::factory()->create([
        'process_number' => '11001400300120260030200',
        'last_activity_date' => Carbon::now()->subDays(3),
    ]);
    OrganizationProcess::query()->create([
        'interest_date' => now()->toDateString(),
        'organization_id' => $this->organization->id,
        'process_id' => $activeProcess->id,
        'status' => OrganizationProcessStatus::ACTIVE->value,
        'is_active' => true,
        'lawyer_role' => ProcessLawyerRole::PLAINTIFF->value,
        'inactivity_alert_level' => SeverityColor::GREEN->value,
    ]);

    Queue::fake();

    $createResponse = $this->postJson('/api/app-user/processes/export', [
        'format' => 'pdf',
        'status' => OrganizationProcessStatus::INACTIVE->value,
        'include_plaintiffs' => true,
        'include_defendants' => true,
        'include_other_subjects' => false,
    ])->assertStatus(202);

    $exportId = $createResponse->json('export.id');

    $job = new GenerateAppUserProcessExportJob($exportId);
    $job->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    /** @var ProcessExport $export */
    $export = ProcessExport::query()->findOrFail($exportId);
    expect($export->status)->toBe(ProcessExportStatus::Completed);
    expect($export->row_count)->toBe(1);
    expect($export->action_row_count)->toBe(0);
    expect((string) $export->file_name)->toEndWith('.pdf');
    expect((string) $export->file_path)->toEndWith('.pdf');
    expect(Storage::disk('local')->exists((string) $export->file_path))->toBeTrue();

    $pdfBytes = (string) Storage::disk('local')->get((string) $export->file_path);
    expect($pdfBytes)->toStartWith('%PDF-');

    Notification::assertSentTo($this->appUser, AppUserProcessExportFinishedNotification::class);

    $this->getJson("/api/app-user/processes/exports/{$exportId}")
        ->assertOk()
        ->assertJsonPath('export.format', 'pdf')
        ->assertJsonPath('export.downloadable', true);

    $this->get("/api/app-user/processes/exports/{$exportId}/download")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->postJson("/api/app-user/processes/exports/{$exportId}/rerun")
        ->assertStatus(202)
        ->assertJsonPath('export.format', 'pdf')
        ->assertJsonPath('export.filters.format', 'pdf')
        ->assertJsonPath('export.filters.status', OrganizationProcessStatus::INACTIVE->value);
});

it('fails gracefully when pdf export exceeds max_pdf_rows limit', function (): void {
    Notification::fake();
    config()->set('process-export.max_pdf_rows', 1);

    foreach (['11001400300120260040100', '11001400300120260040200'] as $number) {
        $process = Process::factory()->create(['process_number' => $number]);
        OrganizationProcess::query()->create([
            'interest_date' => now()->toDateString(),
            'organization_id' => $this->organization->id,
            'process_id' => $process->id,
            'status' => OrganizationProcessStatus::ACTIVE->value,
            'is_active' => true,
        ]);
    }

    $export = ProcessExport::factory()->create([
        'organization_id' => $this->organization->id,
        'requested_by' => $this->appUser->id,
        'status' => ProcessExportStatus::Pending,
        'filters' => [
            'scope' => 'app_user_processes',
            'format' => 'pdf',
        ],
    ]);

    (new GenerateAppUserProcessExportJob($export->id))->handle(
        app(AppUserProcessExportQueryService::class),
        app(AppUserProcessExportActionQueryService::class),
        app(NotifyAppUserProcessExportFinishedService::class),
    );

    $export->refresh();
    expect($export->status)->toBe(ProcessExportStatus::Failed);
    expect($export->row_count)->toBe(2);
    expect($export->error_message)->not->toBeNull();
    Notification::assertSentTo($this->appUser, AppUserProcessExportFinishedNotification::class);
});
