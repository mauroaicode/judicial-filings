<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureApiClientKey;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Src\Application\Shared\Data\ProcessFilterData;
use Src\Domain\AiChat\Models\AiChat;
use Src\Domain\AiChat\Models\AiChatMessage;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\Notification\Models\OrganizationNotificationChannel;
use Src\Domain\Notification\Models\ValidatedNotificationEmail;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Shared\Support\BlindIndex;
use Src\Domain\Shared\Support\EncryptedPayloadDetector;
use Src\Domain\Shared\Support\PiiMasker;

it('encrypts sensitive attributes at rest and decrypts them transparently on read', function (): void {
    $organization = Organization::factory()->create([
        'email' => 'Bufete.Legal@Example.COM',
        'identification' => '900.123.456-7',
        'phone' => '3146020551',
        'address' => 'Calle 5 # 10-20 Cali',
        'contact_person' => 'Laura Mejía',
    ]);

    $raw = DB::table('organizations')->where('id', $organization->id)->first();

    expect($raw->email)->not->toBe('Bufete.Legal@Example.COM')
        ->and(EncryptedPayloadDetector::isEncrypted($raw->email))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($raw->identification))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($raw->phone))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($raw->address))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($raw->contact_person))->toBeTrue()
        ->and($raw->email_hash)->toBe(BlindIndex::email('bufete.legal@example.com'))
        ->and($raw->identification_hash)->toBe(BlindIndex::document('9001234567'))
        ->and($raw->phone_hash)->toBe(BlindIndex::phone('+573146020551'));

    $fresh = Organization::query()->byUuid($organization->uuid)->sole();

    expect($fresh->email)->toBe('Bufete.Legal@Example.COM')
        ->and($fresh->identification)->toBe('900.123.456-7')
        ->and($fresh->phone)->toBe('3146020551')
        ->and($fresh->address)->toBe('Calle 5 # 10-20 Cali')
        ->and($fresh->contact_person)->toBe('Laura Mejía')
        ->and(array_key_exists('email_hash', $fresh->toArray()))->toBeFalse();
});

it('finds app users and organizations through normalized blind indexes', function (): void {
    $appUser = AppUser::factory()->create([
        'email' => 'Abogado.Prueba@Test.CO',
        'identification' => '1.144.098.765',
    ]);

    expect(AppUser::query()->withEmail('  abogado.prueba@test.co ')->sole()->id)->toBe($appUser->id)
        ->and(AppUser::query()->withIdentification('1144098765')->sole()->id)->toBe($appUser->id);

    ValidatedNotificationEmail::remember('NOTIFICACIONES@FIRMA.CO');

    expect(ValidatedNotificationEmail::contains('notificaciones@firma.co'))->toBeTrue();

    $rawValidated = DB::table('validated_notification_emails')
        ->where('email_hash', BlindIndex::email('notificaciones@firma.co'))
        ->value('email');

    expect(EncryptedPayloadDetector::isEncrypted($rawValidated))->toBeTrue();
});

it('encrypts process subjects and litigants while preserving word-based search via token blind indexes', function (): void {
    $organization = Organization::factory()->create();
    $process = Process::factory()->create([
        'litigants' => 'Demandante: DIANA MARÍA ROJAS CAICEDO | Demandado: TRANSPORTES DEL PACÍFICO S.A.S.',
    ]);
    $process->organizations()->attach($organization->id, [
        'interest_date' => now()->toDateString(),
        'is_active' => true,
        'status' => 'active',
    ]);

    $plaintiff = ProcessSubject::factory()->create([
        'subject_type' => ProcessSubject::TYPE_PLAINTIFF,
        'name_or_business_name' => 'DIANA MARÍA ROJAS CAICEDO',
        'identification' => '31.890.123',
    ]);
    $defendant = ProcessSubject::factory()->create([
        'subject_type' => ProcessSubject::TYPE_DEFENDANT,
        'name_or_business_name' => 'TRANSPORTES DEL PACÍFICO S.A.S.',
        'identification' => '805.001.222-3',
    ]);
    $process->subjects()->attach([$plaintiff->id, $defendant->id]);

    $rawProcess = DB::table('processes')->where('id', $process->id)->first();
    $rawPlaintiff = DB::table('process_subjects')->where('id', $plaintiff->id)->first();

    expect(EncryptedPayloadDetector::isEncrypted($rawProcess->litigants))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($rawPlaintiff->name_or_business_name))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($rawPlaintiff->identification))->toBeTrue();

    // Accent-insensitive, order-independent word search on encrypted plaintiff name
    $matchedByName = Process::query()
        ->filters(ProcessFilterData::from(['plaintiff' => 'caicedo diana maria']))
        ->pluck('id')
        ->all();

    expect($matchedByName)->toContain($process->id);

    // Exact normalized identification search on encrypted defendant identification
    $matchedByDoc = Process::query()
        ->filters(ProcessFilterData::from(['defendant' => '8050012223']))
        ->pluck('id')
        ->all();

    expect($matchedByDoc)->toContain($process->id);
});

it('encrypts ai chat messages and notification channels at rest', function (): void {
    $organization = Organization::factory()->create();
    $appUser = AppUser::factory()->create();
    $process = Process::factory()->create();

    $chat = AiChat::factory()->create([
        'organization_id' => $organization->id,
        'process_id' => $process->id,
        'app_user_id' => $appUser->id,
    ]);
    $message = AiChatMessage::factory()->create([
        'ai_chat_id' => $chat->id,
        'content' => 'Estrategia confidencial del radicado 76001...',
    ]);
    $channel = OrganizationNotificationChannel::query()->create([
        'organization_id' => $organization->id,
        'channel_type' => 'whatsapp',
        'channel_value' => '+573001112233',
        'is_active' => true,
        'priority' => 1,
    ]);

    $rawMessage = DB::table('ai_chat_messages')->where('id', $message->id)->value('content');
    $rawChannel = DB::table('organization_notification_channels')->where('id', $channel->id)->first();

    expect(EncryptedPayloadDetector::isEncrypted($rawMessage))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($rawChannel->channel_value))->toBeTrue()
        ->and($rawChannel->channel_value_hash)->toBe(BlindIndex::channelValue('3001112233'))
        ->and($message->fresh()->content)->toBe('Estrategia confidencial del radicado 76001...')
        ->and($channel->fresh()->channel_value)->toBe('+573001112233');
});

it('idempotently encrypts legacy plaintext rows via security:encrypt-existing-data command', function (): void {
    $organization = Organization::factory()->create([
        'email' => 'temp.legacy@example.com',
        'identification' => '900000001',
        'phone' => '3000000000',
        'address' => 'Temp',
        'contact_person' => 'Temp',
    ]);

    // Simulate a legacy unencrypted row in MySQL
    DB::table('organizations')->where('id', $organization->id)->update([
        'email' => 'legacy.firm@example.com',
        'identification' => '900.555.666-1',
        'phone' => '+573146020551',
        'address' => 'Calle 5 # 10-20 Cali',
        'contact_person' => 'Laura Mejía',
        'email_hash' => null,
        'identification_hash' => null,
        'phone_hash' => null,
    ]);

    Artisan::call('security:encrypt-existing-data', ['--table' => 'organizations']);
    $firstPassRaw = DB::table('organizations')->where('id', $organization->id)->first();

    expect(EncryptedPayloadDetector::isEncrypted($firstPassRaw->email))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($firstPassRaw->identification))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($firstPassRaw->phone))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($firstPassRaw->address))->toBeTrue()
        ->and(EncryptedPayloadDetector::isEncrypted($firstPassRaw->contact_person))->toBeTrue()
        ->and($firstPassRaw->email_hash)->toBe(BlindIndex::email('legacy.firm@example.com'))
        ->and($firstPassRaw->identification_hash)->toBe(BlindIndex::document('9005556661'))
        ->and($firstPassRaw->phone_hash)->toBe(BlindIndex::phone('3146020551'))
        ->and($organization->fresh()->email)->toBe('legacy.firm@example.com');

    // Second run must NOT double-encrypt
    Artisan::call('security:encrypt-existing-data', ['--table' => 'organizations']);
    $secondPassRaw = DB::table('organizations')->where('id', $organization->id)->first();

    expect($secondPassRaw->email)->toBe($firstPassRaw->email)
        ->and($organization->fresh()->email)->toBe('legacy.firm@example.com');
});

it('enforces API_CLIENT_KEY header via EnsureApiClientKey middleware when configured', function (): void {
    config()->set('security.api_client_key', 'super-secret-v2-key');
    config()->set('security.api_client_key_header', 'X-App-Key');

    $middleware = new EnsureApiClientKey;
    $next = static fn (): Response => new Response('ok', 200);

    $missingResponse = $middleware->handle(Request::create('/api/v2/test', 'GET'), $next);
    expect($missingResponse->getStatusCode())->toBe(403);

    $wrongRequest = Request::create('/api/v2/test', 'GET');
    $wrongRequest->headers->set('X-App-Key', 'wrong-key');
    expect($middleware->handle($wrongRequest, $next)->getStatusCode())->toBe(403);

    $validRequest = Request::create('/api/v2/test', 'GET');
    $validRequest->headers->set('X-App-Key', 'super-secret-v2-key');
    expect($middleware->handle($validRequest, $next)->getStatusCode())->toBe(200);
});

it('masks personal data for logs and audits via PiiMasker', function (): void {
    expect(PiiMasker::email('laura@notijudicial.com'))->toBe('l***@notijudicial.com')
        ->and(PiiMasker::phone('+573146020551'))->toBe('+573****51')
        ->and(PiiMasker::document('1144098765'))->toBe('******8765')
        ->and(PiiMasker::ip('190.24.112.88'))->toBe('190.24.*.*');
});
