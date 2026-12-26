<?php

declare(strict_types=1);

use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Src\Application\Shared\Mail\ConsolidatedJudicialActionsMailable;
use Src\Application\Shared\Services\Process\GoSync\GoSyncEngineRouter;
use Src\Application\Shared\Services\Process\GoSync\GoSyncHmacSigner;
use Src\Application\Shared\Services\Process\GoSync\GoSyncResultIngester;
use Src\Application\Shared\Services\Process\GoSync\GoSyncStreamDispatcher;
use Src\Domain\JudicialSync\Enums\JudicialSyncDataSource;
use Src\Domain\JudicialSync\Enums\JudicialSyncRunStatus;
use Src\Domain\JudicialSync\Events\JudicialSyncStatusUpdated;
use Src\Domain\JudicialSync\Models\JudicialSyncRun;
use Src\Domain\Keyword\Enums\KeywordStatus;
use Src\Domain\Keyword\Models\Keyword;
use Src\Domain\Notification\Models\NotificationDigest;
use Src\Domain\Notification\Models\OrganizationNotification;
use Src\Domain\Notification\Models\OrganizationNotificationChannel;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessAction;
use Src\Domain\Process\Models\ProcessActionAlertHighlight;

beforeEach(function (): void {
    JudicialSyncRun::query()->delete();
    $this->testPrefix = 'test:laravel-go-sync:'.uniqid('', true);
    config()->set('database.redis.sync_engine.database', '15');
    config()->set('judicial-sync.go_engine.tenant_id', 'test-tenant');
    config()->set('judicial-sync.go_engine.requests_stream', $this->testPrefix.':requests');
    config()->set('judicial-sync.go_engine.results_stream_prefix', $this->testPrefix.':results');
    config()->set('judicial-sync.go_engine.consumer_group', $this->testPrefix.':group');
    config()->set('judicial-sync.go_engine.hmac_secret', 'test-hmac-secret-123');
    config()->set('judicial-sync.auto_digest_after_sync', false);
});

afterEach(function (): void {
    try {
        $redis = Redis::connection('sync_engine');
        $keys = $redis->command('KEYS', [$this->testPrefix.'*']);
        if (is_array($keys) && $keys !== []) {
            $redis->command('DEL', $keys);
        }
        $runKeys = $redis->command('KEYS', ['notijudicial:sync:run:test-tenant:*']);
        if (is_array($runKeys) && $runKeys !== []) {
            $redis->command('DEL', $runKeys);
        }
    } catch (Throwable) {
        // Ignore cleanup errors if Redis is unavailable.
    }
});

it('keeps existing horizon batch behavior untouched when engine is horizon', function (): void {
    Bus::fake();
    config()->set('judicial-sync.engine', 'horizon');

    $organization = Organization::factory()->create();
    $process = Process::factory()->create([
        'process_number' => '76001310301220240011100',
        'is_manual_sync' => false,
    ]);
    $process->organizations()->attach($organization->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
    ]);

    $this->artisan('judicial:sync-processes', ['--radicado' => $process->process_number])
        ->assertSuccessful();

    Bus::assertBatched(fn (PendingBatch $batch): bool => count($batch->jobs) === 1);

    $streamLen = (int) Redis::connection('sync_engine')->command('XLEN', [$this->testPrefix.':requests']);
    expect($streamLen)->toBe(0);
});

it('dispatches signed sync requests to go engine redis stream when engine is go', function (): void {
    Bus::fake();
    config()->set('judicial-sync.engine', 'go');

    $organization = Organization::factory()->create();
    $process = Process::factory()->create([
        'process_id' => 987654,
        'process_number' => '76001310301220240022200',
        'court' => 'JUZGADO 1 CIVIL DE CALI',
        'is_manual_sync' => false,
    ]);
    $process->organizations()->attach($organization->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
    ]);

    $this->artisan('judicial:sync-processes', ['--radicado' => $process->process_number])
        ->assertSuccessful();

    Bus::assertNothingBatched();

    $run = JudicialSyncRun::query()->first();
    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(JudicialSyncRunStatus::BatchPending)
        ->and($run->laravel_batch_id)->toBe('go:'.$run->id)
        ->and($run->processes_queued)->toBe(1);

    $entries = GoSyncStreamDispatcher::rawCommand(
        Redis::connection('sync_engine'),
        'XRANGE',
        [$this->testPrefix.':requests', '-', '+'],
    );
    expect($entries)->toHaveCount(1);

    $rawFields = $entries[0][1];
    $fields = [];
    for ($i = 0; $i + 1 < count($rawFields); $i += 2) {
        $fields[(string) $rawFields[$i]] = (string) $rawFields[$i + 1];
    }

    $payloadStr = $fields['payload'] ?? '';
    $signature = $fields['signature'] ?? '';

    $signer = resolve(GoSyncHmacSigner::class);
    expect($signer->verify($payloadStr, $signature))->toBeTrue();

    $decoded = json_decode($payloadStr, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['tenant_id'])->toBe('test-tenant')
        ->and($decoded['run_id'])->toBe($run->id)
        ->and($decoded['process_number'])->toBe('76001310301220240022200')
        ->and($decoded['known_instances'])->toHaveCount(1)
        ->and($decoded['known_instances'][0]['judicial_id'])->toBe(987654);
});

it('partitions radicados deterministically in canary mode', function (): void {
    config()->set('judicial-sync.engine', 'canary');
    config()->set('judicial-sync.go_canary_percent', 25);

    $router = resolve(GoSyncEngineRouter::class);
    $numbers = [];
    for ($i = 0; $i < 100; $i++) {
        $numbers[] = sprintf('760013103012202400%05d', $i);
    }

    $split1 = $router->partition($numbers);
    $split2 = $router->partition($numbers);

    expect($split1)->toBe($split2)
        ->and(count($split1['go']) + count($split1['horizon']))->toBe(100)
        ->and(count($split1['go']))->toBeGreaterThan(0)
        ->and(count($split1['horizon']))->toBeGreaterThan(0);
});

it('ingests go engine changed snapshot and finalizes run with zero outbound HTTP calls', function (): void {
    Http::fake();
    Queue::fake();

    $organization = Organization::factory()->create();
    $process = Process::factory()->create([
        'process_id' => 445566,
        'process_number' => '76001310301220240033300',
        'court' => 'JUZGADO 3 CIVIL DE CALI',
        'is_manual_sync' => false,
    ]);
    $process->organizations()->attach($organization->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
    ]);

    $run = JudicialSyncRun::startRun($process->process_number, JudicialSyncDataSource::JudicialBranch);
    $run->markGoEngineQueued(1);

    $ingester = resolve(GoSyncResultIngester::class);

    // 1. Ingest changed result from Go (contains a new CONSULTA action + a second instance)
    $ingester->handle([
        'schema_version' => 1,
        'job_id' => 'job-1',
        'tenant_id' => 'test-tenant',
        'run_id' => $run->id,
        'source' => 'judicial_branch',
        'process_number' => $process->process_number,
        'status' => 'changed',
        'notify' => true,
        'processes' => [
            [
                'idProceso' => 445566,
                'llaveProceso' => $process->process_number,
                'despacho' => 'JUZGADO 3 CIVIL DE CALI',
                'departamento' => 'VALLE DEL CAUCA',
                'fechaUltimaActuacion' => now()->format('Y-m-d'),
                'esPrivado' => false,
            ],
        ],
        'instances' => [
            [
                'judicial_id' => 445566,
                'is_new_instance' => false,
                'actuaciones' => [
                    [
                        'idRegActuacion' => 777001,
                        'fechaActuacion' => now()->format('Y-m-d').'T00:00:00',
                        'fechaRegistro' => now()->format('Y-m-d').'T00:00:00',
                        'actuacion' => 'ENVIA A CONSULTA SUPERIOR',
                        'anotacion' => 'Se remite expediente en CONSULTA',
                        'conDocumentos' => false,
                    ],
                ],
                'sujetos' => [],
            ],
        ],
    ]);

    // 2. Ingest run_completed event
    $ingester->handle([
        'schema_version' => 1,
        'job_id' => 'run-completed:'.$run->id,
        'tenant_id' => 'test-tenant',
        'run_id' => $run->id,
        'source' => 'judicial_branch',
        'status' => 'run_completed',
        'run_summary' => [
            'total' => 1,
            'processed' => 1,
            'changed' => 1,
            'unchanged' => 0,
            'failed' => 0,
        ],
    ]);

    Http::assertNothingSent();

    $action = ProcessAction::query()->where('process_id', $process->id)->where('action_registration_id', 777001)->first();
    expect($action)->not->toBeNull()
        ->and($action->action)->toBe('ENVIA A CONSULTA SUPERIOR');

    $notification = OrganizationNotification::query()
        ->where('organization_id', $organization->id)
        ->where('notifiable_id', $action->id)
        ->first();
    expect($notification)->not->toBeNull();

    $run->refresh();
    expect($run->status)->toBe(JudicialSyncRunStatus::BatchCompleted)
        ->and($run->failed_jobs_count)->toBe(0)
        ->and($run->batch_finished_at)->not->toBeNull();
});

it('consumes signed go engine results from redis stream via artisan command', function (): void {
    Http::fake();
    Queue::fake();

    $run = JudicialSyncRun::startRun(null, JudicialSyncDataSource::JudicialBranch);
    $run->markGoEngineQueued(1);

    $dispatcher = resolve(GoSyncStreamDispatcher::class);
    $signer = resolve(GoSyncHmacSigner::class);

    $payload = json_encode([
        'schema_version' => 1,
        'job_id' => 'run-completed:'.$run->id,
        'tenant_id' => 'test-tenant',
        'run_id' => $run->id,
        'source' => 'judicial_branch',
        'status' => 'run_completed',
        'run_summary' => [
            'total' => 1,
            'processed' => 1,
            'changed' => 0,
            'unchanged' => 1,
            'failed' => 0,
        ],
    ], JSON_THROW_ON_ERROR);

    GoSyncStreamDispatcher::rawCommand(Redis::connection('sync_engine'), 'XADD', [
        $dispatcher->resultsStream(),
        '*',
        'payload',
        $payload,
        'signature',
        $signer->sign($payload),
    ]);

    $this->artisan('judicial:consume-go-sync-results', ['--once' => true])
        ->assertSuccessful();

    $run->refresh();
    expect($run->status)->toBe(JudicialSyncRunStatus::BatchCompleted)
        ->and($run->batch_finished_at)->not->toBeNull();
});

it('verifies full horizon parity for shared radicado, keywords, alerts, digest emails and reverb events', function (): void {
    Http::fake();
    Mail::fake();
    Event::fake([JudicialSyncStatusUpdated::class]);
    config()->set('judicial-sync.engine', 'go');
    config()->set('judicial-sync.auto_digest_after_sync', true);

    $orgA = Organization::factory()->create(['name' => 'Firma Alpha']);
    $orgB = Organization::factory()->create(['name' => 'Firma Beta']);

    OrganizationNotificationChannel::query()->create([
        'organization_id' => $orgA->id,
        'channel_type' => 'email',
        'channel_value' => 'alpha@mailtrap.test',
        'is_active' => true,
        'validated_at' => now(),
        'priority' => 1,
    ]);
    OrganizationNotificationChannel::query()->create([
        'organization_id' => $orgB->id,
        'channel_type' => 'email',
        'channel_value' => 'beta@mailtrap.test',
        'is_active' => true,
        'validated_at' => now(),
        'priority' => 1,
    ]);

    Keyword::query()->create([
        'organization_id' => $orgA->id,
        'name' => 'Consulta y Sentencia',
        'keyword' => 'CONSULTA',
        'status' => KeywordStatus::ACTIVE,
        'severity_color' => 'red',
    ]);
    Keyword::query()->create([
        'organization_id' => $orgB->id,
        'name' => 'Remate',
        'keyword' => 'REMATE',
        'status' => KeywordStatus::ACTIVE,
        'severity_color' => 'yellow',
    ]);

    $sharedRadicado = '76001310301220240099900';
    $process = Process::factory()->create([
        'process_id' => 99988877,
        'process_number' => $sharedRadicado,
        'court' => 'JUZGADO 10 CIVIL DEL CIRCUITO DE CALI',
        'is_manual_sync' => false,
        'last_api_update' => now()->subDays(5),
    ]);
    $pivot = ['interest_date' => now()->subDays(10)->toDateString(), 'is_active' => true];
    $process->organizations()->attach([$orgA->id => $pivot, $orgB->id => $pivot]);

    // 1. Dispatch via daily cron -> must publish ONLY 1 request for both organizations.
    $this->artisan('judicial:sync-processes', ['--radicado' => $sharedRadicado])
        ->assertSuccessful();

    $streamLen = (int) Redis::connection('sync_engine')->command('XLEN', [$this->testPrefix.':requests']);
    expect($streamLen)->toBe(1);

    $run = JudicialSyncRun::query()->latest('created_at')->firstOrFail();

    // 2. Simulate Go Engine changed result with CONSULTA keyword action + run_completed.
    $ingester = resolve(GoSyncResultIngester::class);
    $ingester->handle([
        'schema_version' => 1,
        'job_id' => 'job-shared-1',
        'tenant_id' => 'test-tenant',
        'run_id' => $run->id,
        'source' => 'judicial_branch',
        'process_number' => $sharedRadicado,
        'status' => 'changed',
        'notify' => true,
        'processes' => [
            [
                'idProceso' => 99988877,
                'llaveProceso' => $sharedRadicado,
                'despacho' => 'JUZGADO 10 CIVIL DEL CIRCUITO DE CALI',
                'departamento' => 'VALLE DEL CAUCA',
                'fechaUltimaActuacion' => now()->format('Y-m-d'),
                'esPrivado' => false,
            ],
        ],
        'instances' => [
            [
                'judicial_id' => 99988877,
                'is_new_instance' => false,
                'actuaciones' => [
                    [
                        'idRegActuacion' => 888999001,
                        'fechaActuacion' => now()->format('Y-m-d').'T00:00:00',
                        'fechaRegistro' => now()->format('Y-m-d').'T00:00:00',
                        'actuacion' => 'REMITE EN CONSULTA AL SUPERIOR',
                        'anotacion' => 'Se remite expediente en grado jurisdiccional de CONSULTA',
                        'conDocumentos' => false,
                    ],
                ],
                'sujetos' => [],
            ],
        ],
    ]);

    $ingester->handle([
        'schema_version' => 1,
        'job_id' => 'run-completed:'.$run->id,
        'tenant_id' => 'test-tenant',
        'run_id' => $run->id,
        'source' => 'judicial_branch',
        'status' => 'run_completed',
        'run_summary' => [
            'total' => 1,
            'processed' => 1,
            'changed' => 1,
            'unchanged' => 0,
            'failed' => 0,
        ],
    ]);

    // 3. Assert 0 outbound Rama Judicial HTTP calls from Laravel, 1 ProcessAction, keyword alerts, highlights, digests, emails & Reverb!
    Http::assertNotSent(fn (\Illuminate\Http\Client\Request $request): bool => str_contains($request->url(), 'ramajudicial.gov.co'));

    $actions = ProcessAction::query()->where('process_id', $process->id)->get();
    expect($actions)->toHaveCount(1);
    $action = $actions->first();

    // Org A matched CONSULTA (red alert + highlight); Org B only gets standard actuacion.
    $orgAAlert = OrganizationNotification::query()
        ->where('organization_id', $orgA->id)
        ->where('notifiable_id', $action->id)
        ->where('notification_type', 'actuacion_alerta')
        ->first();
    expect($orgAAlert)->not->toBeNull()
        ->and($orgAAlert->severity_color)->toBe('red')
        ->and($orgAAlert->is_email_notified)->toBeTrue();

    $orgBAlert = OrganizationNotification::query()
        ->where('organization_id', $orgB->id)
        ->where('notifiable_id', $action->id)
        ->where('notification_type', 'actuacion_alerta')
        ->first();
    expect($orgBAlert)->toBeNull();

    $orgBStandard = OrganizationNotification::query()
        ->where('organization_id', $orgB->id)
        ->where('notifiable_id', $action->id)
        ->where('notification_type', 'actuacion')
        ->first();
    expect($orgBStandard)->not->toBeNull()
        ->and($orgBStandard->is_email_notified)->toBeTrue();

    expect(ProcessActionAlertHighlight::query()->where('process_action_id', $action->id)->where('organization_id', $orgA->id)->count())
        ->toBeGreaterThan(0);

    // Consolidated digests & emails sent to BOTH organizations independently.
    expect(NotificationDigest::query()->where('organization_id', $orgA->id)->count())->toBe(1)
        ->and(NotificationDigest::query()->where('organization_id', $orgB->id)->count())->toBe(1);

    Mail::assertSent(ConsolidatedJudicialActionsMailable::class, fn ($m): bool => $m->hasTo('alpha@mailtrap.test'));
    Mail::assertSent(ConsolidatedJudicialActionsMailable::class, fn ($m): bool => $m->hasTo('beta@mailtrap.test'));

    // Reverb live status events emitted cleanly (started, batch_pending, batch_completed).
    Event::assertDispatched(JudicialSyncStatusUpdated::class, fn (JudicialSyncStatusUpdated $e): bool => $e->status === JudicialSyncRunStatus::BatchCompleted && $e->queuePendingJobs === 0 && ! $e->isActive);
});
