<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Src\Application\Shared\Mail\ChristmasGreetingMailable;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\User\Models\User;
use Throwable;

class SendChristmasGreetingCommand extends Command
{
    protected $signature = 'judicial:send-christmas-greeting
                            {--test-email= : Enviar un único correo de prueba a esta dirección}
                            {--test-name= : Nombre opcional a mostrar en el correo de prueba}
                            {--only-app-users : Enviar únicamente a usuarios AppUser (omitir administradores)}
                            {--dry-run : Mostrar destinatarios sin enviar correos}
                            {--sync : Enviar de forma síncrona en lugar de encolar en Horizon}
                            {--queue=notifications-email : Cola de Horizon a utilizar al encolar}
                            {--stagger-seconds=1 : Segundos de separación entre correos encolados}
                            {--force : Omitir confirmación interactiva antes del envío masivo}';

    protected $description = 'Envía la tarjeta navideña de agradecimiento a todos los usuarios registrados (incluidos usuarios y organizaciones inactivas).';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $testEmail = $this->option('test-email');

        if (is_string($testEmail) && trim($testEmail) !== '') {
            return $this->handleTestSend(trim($testEmail), $dryRun);
        }

        $onlyAppUsers = (bool) $this->option('only-app-users');
        $sync = (bool) $this->option('sync');
        $queue = (string) ($this->option('queue') ?: 'notifications-email');
        $staggerSeconds = max(0, (int) $this->option('stagger-seconds'));

        $recipients = $this->collectRecipients($onlyAppUsers);

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Asunto', ChristmasGreetingMailable::SUBJECT],
                ['AppUsers encontrados', (string) $recipients['app_users_count']],
                ['Admins encontrados', (string) $recipients['admins_count']],
                ['Destinatarios únicos válidos', (string) count($recipients['items'])],
                ['Correos omitidos (inválidos/duplicados)', (string) $recipients['skipped_count']],
                ['Modo', $sync ? 'Síncrono' : "Encolado (cola: {$queue}, stagger: {$staggerSeconds}s)"],
            ],
        );

        if ($recipients['items'] === []) {
            $this->warn('No se encontraron destinatarios válidos.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn('[DRY RUN] No se enviarán correos.');
            foreach (array_slice($recipients['items'], 0, 25) as $recipient) {
                $this->line("  → {$recipient['email']} ({$recipient['name']})");
            }
            if (count($recipients['items']) > 25) {
                $remaining = count($recipients['items']) - 25;
                $this->line("  ... y {$remaining} destinatarios más.");
            }

            return self::SUCCESS;
        }

        if (! (bool) $this->option('force') && ! $this->confirm(
            '¿Confirmas el envío del correo de Navidad a '.count($recipients['items']).' destinatarios?'
        )) {
            $this->warn('Envío cancelado.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        foreach ($recipients['items'] as $index => $recipient) {
            $mailable = new ChristmasGreetingMailable($recipient['name']);

            try {
                if ($sync) {
                    Mail::to($recipient['email'])->send($mailable);
                } else {
                    $mailable->onQueue($queue);
                    if ($staggerSeconds > 0 && $index > 0) {
                        Mail::to($recipient['email'])->later(now()->addSeconds($index * $staggerSeconds), $mailable);
                    } else {
                        Mail::to($recipient['email'])->queue($mailable);
                    }
                }

                $sent++;
            } catch (Throwable $e) {
                $failed++;
                $this->error("  ✗ Error enviando a {$recipient['email']}: {$e->getMessage()}");
                Log::error('Failed to send Christmas greeting email', [
                    'email' => $recipient['email'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $actionLabel = $sync ? 'enviados' : 'encolados';
        $this->info("Proceso finalizado: {$sent} correos {$actionLabel}, {$failed} fallidos.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function handleTestSend(string $email, bool $dryRun): int
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("El correo de prueba no es válido: {$email}");

            return self::FAILURE;
        }

        $testNameOption = $this->option('test-name');
        $recipientName = is_string($testNameOption) && trim($testNameOption) !== ''
            ? trim($testNameOption)
            : 'Usuario de prueba';

        if ($dryRun) {
            $this->warn("[DRY RUN] Se enviaría correo de prueba a {$email} ({$recipientName}).");

            return self::SUCCESS;
        }

        Mail::to($email)->send(new ChristmasGreetingMailable($recipientName));

        $this->info("Correo de prueba enviado exitosamente a {$email} ({$recipientName}).");

        return self::SUCCESS;
    }

    /**
     * Recopila todos los usuarios registrados sin filtrar por estado activo/inactivo
     * del usuario ni de sus organizaciones, deduplicando por correo electrónico.
     *
     * @return array{
     *     app_users_count: int,
     *     admins_count: int,
     *     skipped_count: int,
     *     items: list<array{email: string, name: string|null}>
     * }
     */
    private function collectRecipients(bool $onlyAppUsers): array
    {
        $uniqueByEmail = [];
        $skipped = 0;

        $appUsers = AppUser::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('created_at')
            ->get(['name', 'last_name', 'email']);

        foreach ($appUsers as $appUser) {
            $normalized = $this->normalizeEmail((string) $appUser->email);
            if ($normalized === null || isset($uniqueByEmail[$normalized])) {
                $skipped++;

                continue;
            }

            $uniqueByEmail[$normalized] = [
                'email' => $normalized,
                'name' => $this->formatFullName($appUser->name, $appUser->last_name),
            ];
        }

        $adminsCount = 0;
        if (! $onlyAppUsers) {
            $admins = User::query()
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->orderBy('created_at')
                ->get(['name', 'last_name', 'email']);

            $adminsCount = $admins->count();

            foreach ($admins as $admin) {
                $normalized = $this->normalizeEmail((string) $admin->email);
                if ($normalized === null || isset($uniqueByEmail[$normalized])) {
                    $skipped++;

                    continue;
                }

                $uniqueByEmail[$normalized] = [
                    'email' => $normalized,
                    'name' => $this->formatFullName($admin->name, $admin->last_name),
                ];
            }
        }

        return [
            'app_users_count' => $appUsers->count(),
            'admins_count' => $adminsCount,
            'skipped_count' => $skipped,
            'items' => array_values($uniqueByEmail),
        ];
    }

    private function normalizeEmail(string $email): ?string
    {
        $normalized = strtolower(trim($email));

        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalized;
    }

    private function formatFullName(?string $name, ?string $lastName): ?string
    {
        $fullName = trim(trim((string) $name).' '.trim((string) $lastName));

        return $fullName !== '' ? $fullName : null;
    }
}
