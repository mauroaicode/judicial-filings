<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Random\RandomException;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiRadicadoConsultService;
use Src\Application\Shared\EkoguiAudit\Support\EkoguiAuditStorage;
use Src\Application\Shared\Exceptions\ApiForbiddenOrRateLimitException;
use Src\Application\Shared\Exceptions\ApiProxyFailureException;
use Throwable;

class ConsultEkoguiRadicadoJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** @var int */
    public $tries = 3;

    /** @var int */
    public $timeout = 120;

    public function __construct(
        public string $runId,
        public string $radicado,
        ?string $queue = null,
    ) {
        $config = config('judicial-sync.jobs.sync_process', []);
        $this->queue = $queue ?: ($config['queue'] ?? 'judicial-sync');
        $this->tries = (int) ($config['tries'] ?? 3);
        $this->timeout = (int) ($config['timeout'] ?? 120);
        if (! empty($config['connection'])) {
            $this->connection = $config['connection'];
        }
    }

    /**
     * @throws Throwable
     * @throws RandomException
     */
    public function handle(
        EkoguiRadicadoConsultService $consultService,
        EkoguiAuditStorage $storage,
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $channel = config('judicial-sync.log_channel', 'judicial_sync_notifications');

        try {
            $result = $consultService->consult($this->radicado);
            $storage->writeResult($this->runId, $this->radicado, $result);
        } catch (ApiForbiddenOrRateLimitException $e) {
            if ($this->attempts() < $this->tries) {
                $delay = $this->resolveRateLimitDelay($e);

                Log::channel($channel)->warning('ConsultEkoguiRadicadoJob rate-limited, will retry', [
                    'run_id' => $this->runId,
                    'radicado' => $this->radicado,
                    'attempt' => $this->attempts(),
                    'release_seconds' => $delay,
                    'message' => $e->getMessage(),
                ]);

                $this->release($delay);

                return;
            }

            $this->persistFailure($storage, 'Bloqueo WAF / Rate limit (403/429) tras reintentos: '.$e->getMessage());
            throw $e;
        } catch (ApiProxyFailureException $e) {
            if ($this->attempts() < $this->tries) {
                $delay = (int) config('judicial-sync.retry_release_seconds_for_proxy_failure', 5);

                Log::channel($channel)->warning('ConsultEkoguiRadicadoJob proxy failure, will retry with next IP', [
                    'run_id' => $this->runId,
                    'radicado' => $this->radicado,
                    'attempt' => $this->attempts(),
                    'release_seconds' => $delay,
                    'message' => $e->getMessage(),
                ]);

                $this->release($delay);

                return;
            }

            $this->persistFailure($storage, 'Fallo de proxy/conexión tras reintentos: '.$e->getMessage());
            throw $e;
        } catch (Throwable $e) {
            $this->persistFailure($storage, 'Error inesperado: '.$e->getMessage());
            throw $e;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $storage = resolve(EkoguiAuditStorage::class);
        $existing = $storage->readResult($this->runId, $this->radicado);

        if ($existing === null || ($existing['status'] ?? null) === EkoguiRadicadoConsultService::STATUS_FAILED) {
            $reason = $exception instanceof \Throwable
                ? 'Fallo definitivo del job: '.$exception->getMessage()
                : 'Fallo definitivo del job sin detalle de excepción';

            $this->persistFailure($storage, $reason);
        }
    }

    private function persistFailure(EkoguiAuditStorage $storage, string $reason): void
    {
        $storage->writeResult($this->runId, $this->radicado, [
            'radicado' => $this->radicado,
            'status' => EkoguiRadicadoConsultService::STATUS_FAILED,
            'error_reason' => $reason,
            'consulted_at' => now()->toIso8601String(),
            'instances' => [],
        ]);
    }

    /**
     * @throws RandomException
     */
    private function resolveRateLimitDelay(ApiForbiddenOrRateLimitException $e): int
    {
        if ($e->retryAfter !== null && $e->retryAfter > 0) {
            return $e->retryAfter;
        }

        $proxyEnabled = config('judicial-branch.proxy.enabled', false);
        $base = $proxyEnabled
            ? (int) config('judicial-sync.retry_release_seconds_for_rate_limit_proxy', 5)
            : (int) config('judicial-sync.retry_release_seconds_for_rate_limit', 60);

        $exponential = (int) min(3600, max($base, 2 ** $this->attempts()));

        return $exponential + random_int(1, 3);
    }
}
