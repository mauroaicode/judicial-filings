<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Src\Application\Shared\Mail\ChristmasGreetingMailable;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\User\Enums\UserStatus;
use Src\Domain\User\Models\User;

beforeEach(function (): void {
    AppUser::query()->delete();
    User::query()->delete();
    Organization::query()->delete();
});

it('renders christmas greeting email with card, custom subject, no duplicate header logo, and default footer', function (): void {
    $mailable = new ChristmasGreetingMailable('María Gómez');

    $mailable->assertHasSubject('NotiJudicial — En Navidad celebramos la confianza que nos une');

    $html = $mailable->render();

    expect($html)
        ->toContain('Feliz Navidad y un próspero Año Nuevo')
        ->toContain('Hola, María Gómez')
        ->toContain('Todos los derechos reservados.')
        ->not->toContain('Ir a NotiJudicial')
        ->not->toContain('logo-notijudicial-grande.png');
});

it('sends a single test email when test-email option is provided', function (): void {
    Mail::fake();

    AppUser::factory()->create(['email' => 'abogado@example.com']);

    $this->artisan('judicial:send-christmas-greeting', [
        '--test-email' => 'prueba@notijudicial.com',
        '--test-name' => 'Mauricio Gutiérrez',
    ])->assertSuccessful();

    Mail::assertSent(ChristmasGreetingMailable::class, 1);
    Mail::assertSent(ChristmasGreetingMailable::class, function (ChristmasGreetingMailable $mail): bool {
        return $mail->hasTo('prueba@notijudicial.com')
            && $mail->recipientName === 'Mauricio Gutiérrez'
            && $mail->envelope()->subject === 'NotiJudicial — En Navidad celebramos la confianza que nos une';
    });
});

it('queues christmas greeting for all registered users including inactive users and inactive organizations without duplicates', function (): void {
    Mail::fake();

    $activeOrg = Organization::factory()->create(['is_active' => true]);
    $inactiveOrg = Organization::factory()->create(['is_active' => false]);

    $activeAppUser = AppUser::factory()->create([
        'name' => 'Ana',
        'last_name' => 'Activa',
        'email' => 'ana@example.com',
    ]);
    $activeAppUser->organizations()->attach($activeOrg->id, ['is_owner' => true]);

    $inactiveOrgAppUser = AppUser::factory()->create([
        'name' => 'Carlos',
        'last_name' => 'Inactivo',
        'email' => 'carlos@example.com',
    ]);
    $inactiveOrgAppUser->organizations()->attach($inactiveOrg->id, ['is_owner' => false]);

    AppUser::factory()->create([
        'name' => 'Laura',
        'last_name' => 'SinOrg',
        'email' => 'laura@example.com',
    ]);

    User::factory()->create([
        'name' => 'Admin',
        'last_name' => 'Activo',
        'email' => 'admin.activo@example.com',
        'password' => 'Password123!',
        'state' => UserStatus::ACTIVE,
    ]);

    User::factory()->create([
        'name' => 'Admin',
        'last_name' => 'Inactivo',
        'email' => 'admin.inactivo@example.com',
        'password' => 'Password123!',
        'state' => UserStatus::INACTIVE,
    ]);

    // Duplicate email across tables should only be sent once
    User::factory()->create([
        'name' => 'Ana',
        'last_name' => 'Duplicada',
        'email' => 'ANA@example.com',
        'password' => 'Password123!',
        'state' => UserStatus::ACTIVE,
    ]);

    $this->artisan('judicial:send-christmas-greeting', [
        '--force' => true,
        '--stagger-seconds' => 0,
    ])->assertSuccessful();

    Mail::assertQueued(ChristmasGreetingMailable::class, 5);

    foreach ([
        'ana@example.com',
        'carlos@example.com',
        'laura@example.com',
        'admin.activo@example.com',
        'admin.inactivo@example.com',
    ] as $email) {
        Mail::assertQueued(ChristmasGreetingMailable::class, fn (ChristmasGreetingMailable $mail): bool => $mail->hasTo($email)
            && $mail->queue === 'notifications-email');
    }
});

it('does not send any emails when dry-run option is enabled', function (): void {
    Mail::fake();

    AppUser::factory()->create(['email' => 'uno@example.com']);
    User::factory()->create([
        'email' => 'dos@example.com',
        'password' => 'Password123!',
        'state' => UserStatus::INACTIVE,
    ]);

    $this->artisan('judicial:send-christmas-greeting', [
        '--dry-run' => true,
    ])->assertSuccessful();

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});
