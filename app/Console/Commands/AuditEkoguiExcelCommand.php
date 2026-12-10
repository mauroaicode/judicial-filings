<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Bus\Batch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Src\Application\Shared\EkoguiAudit\Jobs\ConsultEkoguiRadicadoJob;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiAuditExcelBuilderService;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiExcelReaderService;
use Src\Application\Shared\EkoguiAudit\Services\EkoguiRadicadoConsultService;
use Src\Application\Shared\EkoguiAudit\Support\EkoguiAuditStorage;
use Src\Application\Shared\Exceptions\ApiForbiddenOrRateLimitException;
use Src\Application\Shared\Exceptions\ApiProxyFailureException;
use Throwable;

class AuditEkoguiExcelCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'judicial:audit-ekogui-excel
                            {file? : Ruta al archivo Excel de EKOGUI (.xlsx)}
                            {--sheet=ACTIVOS : Nombre de la hoja a procesar}
                            {--output= : Ruta de salida del Excel (por defecto se crea al lado del archivo original)}
                            {--sync : Ejecutar consultas síncronamente sin cola Horizon}
                            {--queue=judicial-sync : Cola de Horizon para despachar los jobs}
                            {--limit= : Limitar a las primeras N filas del Excel (útil para pruebas)}
                            {--wait : Esperar en consola mostrando progreso hasta que el batch de Horizon termine}
                            {--rebuild= : Regenerar el Excel desde un run_id ya consultado sin volver a llamar a la API}';

    /**
     * @var string
     */
    protected $description = 'Consulta radicados de un Excel EKOGUI en Rama Judicial, compara sujetos procesales y genera el Excel de resultados con informe final';

    public function handle(
        EkoguiExcelReaderService $reader,
        EkoguiRadicadoConsultService $consultService,
        EkoguiAuditStorage $storage,
        EkoguiAuditExcelBuilderService $excelBuilder,
    ): int {
        $rebuildRunId = $this->option('rebuild');
        if (is_string($rebuildRunId) && trim($rebuildRunId) !== '') {
            return $this->handleRebuild(trim($rebuildRunId), $excelBuilder);
        }

        $fileArg = $this->argument('file');
        if (! is_string($fileArg) || trim($fileArg) === '') {
            $this->error('Debes indicar la ruta del archivo Excel o usar --rebuild=<run_id>.');

            return self::FAILURE;
        }

        $inputPath = $this->resolveFilePath(trim($fileArg));
        if (! is_file($inputPath)) {
            $this->error("No se encontró el archivo Excel: {$inputPath}");

            return self::FAILURE;
        }

        $sheetName = (string) ($this->option('sheet') ?: 'ACTIVOS');
        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption) && (int) $limitOption > 0 ? (int) $limitOption : null;
        $outputPath = $this->resolveOutputPath($inputPath, $this->option('output'));

        $this->info("Leyendo archivo: {$inputPath} (hoja: {$sheetName})...");

        try {
            $rows = $reader->read($inputPath, $sheetName, $limit);
        } catch (Throwable $e) {
            $this->error('Error leyendo Excel: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->warn("No se encontraron filas con datos en la hoja '{$sheetName}'.");

            return self::SUCCESS;
        }

        $uniqueRadicados = [];
        $invalidCount = 0;
        foreach ($rows as $row) {
            if (! $row->isValidRadicado) {
                $invalidCount++;

                continue;
            }
            $uniqueRadicados[$row->radicado] = true;
        }
        $uniqueRadicadoList = array_keys($uniqueRadicados);

        $runId = now()->format('Ymd_His').'_'.Str::lower(Str::random(6));

        $storage->writeManifest($runId, [
            'run_id' => $runId,
            'input_path' => $inputPath,
            'output_path' => $outputPath,
            'sheet_name' => $sheetName,
            'started_at' => now()->toDateTimeString(),
            'total_rows' => count($rows),
            'unique_radicados' => count($uniqueRadicadoList),
            'invalid_rows' => $invalidCount,
            'rows' => array_map(static fn ($r): array => $r->toArray(), $rows),
        ]);

        $this->info(sprintf(
            'Run ID: %s | Filas leídas: %d | Radicados únicos válidos (23d): %d | Inválidos: %d',
            $runId,
            count($rows),
            count($uniqueRadicadoList),
            $invalidCount,
        ));
        $this->info("Excel de salida: {$outputPath}");

        if ($uniqueRadicadoList === []) {
            $summary = $excelBuilder->buildFromRun($runId);
            $this->renderSummary($summary);

            return self::SUCCESS;
        }

        if ((bool) $this->option('sync')) {
            return $this->runSynchronously($runId, $uniqueRadicadoList, $consultService, $storage, $excelBuilder);
        }

        return $this->dispatchBatch($runId, $uniqueRadicadoList, $outputPath, $excelBuilder);
    }

    /**
     * @param  list<string>  $radicados
     */
    private function runSynchronously(
        string $runId,
        array $radicados,
        EkoguiRadicadoConsultService $consultService,
        EkoguiAuditStorage $storage,
        EkoguiAuditExcelBuilderService $excelBuilder,
    ): int {
        $this->info('Ejecutando en modo síncrono (--sync)...');
        $bar = $this->output->createProgressBar(count($radicados));
        $bar->start();

        $maxAttempts = max(1, (int) config('judicial-sync.jobs.sync_process.tries', 3));

        foreach ($radicados as $radicado) {
            $result = null;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $result = $consultService->consult($radicado);
                    break;
                } catch (ApiForbiddenOrRateLimitException $e) {
                    if ($attempt < $maxAttempts) {
                        $delay = $e->retryAfter !== null && $e->retryAfter > 0 ? min(30, $e->retryAfter) : (2 ** $attempt);
                        Sleep::sleep($delay);

                        continue;
                    }
                    $result = [
                        'radicado' => $radicado,
                        'status' => EkoguiRadicadoConsultService::STATUS_FAILED,
                        'error_reason' => 'Bloqueo WAF / Rate limit (403/429) tras reintentos: '.$e->getMessage(),
                        'consulted_at' => now()->toIso8601String(),
                        'instances' => [],
                    ];
                } catch (ApiProxyFailureException $e) {
                    if ($attempt < $maxAttempts) {
                        Sleep::sleep(min(10, 2 * $attempt));

                        continue;
                    }
                    $result = [
                        'radicado' => $radicado,
                        'status' => EkoguiRadicadoConsultService::STATUS_FAILED,
                        'error_reason' => 'Fallo de proxy/conexión tras reintentos: '.$e->getMessage(),
                        'consulted_at' => now()->toIso8601String(),
                        'instances' => [],
                    ];
                } catch (Throwable $e) {
                    $result = [
                        'radicado' => $radicado,
                        'status' => EkoguiRadicadoConsultService::STATUS_FAILED,
                        'error_reason' => 'Error inesperado: '.$e->getMessage(),
                        'consulted_at' => now()->toIso8601String(),
                        'instances' => [],
                    ];
                    break;
                }
            }

            if ($result !== null) {
                $storage->writeResult($runId, $radicado, $result);
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('Generando archivo Excel de resultados...');
        $summary = $excelBuilder->buildFromRun($runId);
        $this->renderSummary($summary);

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $radicados
     */
    private function dispatchBatch(
        string $runId,
        array $radicados,
        string $outputPath,
        EkoguiAuditExcelBuilderService $excelBuilder,
    ): int {
        $queue = (string) ($this->option('queue') ?: 'judicial-sync');
        $channel = config('judicial-sync.log_channel', 'judicial_sync_notifications');

        $jobs = [];
        foreach ($radicados as $radicado) {
            $jobs[] = new ConsultEkoguiRadicadoJob($runId, $radicado, $queue);
        }

        $batch = Bus::batch($jobs)
            ->name("EKOGUI Audit {$runId}")
            ->allowFailures()
            ->finally(function (Batch $batch) use ($runId, $channel): void {
                try {
                    $summary = app(EkoguiAuditExcelBuilderService::class)->buildFromRun($runId);
                    Log::channel($channel)->info('AuditEkoguiExcelCommand: Excel generado al finalizar batch', [
                        'run_id' => $runId,
                        'batch_id' => $batch->id,
                        'summary' => $summary,
                    ]);
                } catch (Throwable $e) {
                    Log::channel($channel)->error('AuditEkoguiExcelCommand: Error generando Excel al finalizar batch', [
                        'run_id' => $runId,
                        'batch_id' => $batch->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            })
            ->onQueue($queue)
            ->dispatch();

        $this->info("Batch despachado en Horizon (cola '{$queue}'): {$batch->id}");
        $this->info("Al finalizar todos los jobs, el Excel se generará automáticamente en: {$outputPath}");
        $this->line("Si necesitas regenerar el Excel luego sin volver a consultar: php artisan judicial:audit-ekogui-excel --rebuild={$runId}");

        if (! (bool) $this->option('wait')) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->info('Esperando finalización del batch (--wait)...');

        $bar = $this->output->createProgressBar(count($radicados));
        $bar->start();

        $lastProcessed = 0;
        while (true) {
            $current = Bus::findBatch($batch->id);
            if ($current === null) {
                break;
            }

            $processed = $current->processedJobs();
            if ($processed > $lastProcessed) {
                $bar->advance($processed - $lastProcessed);
                $lastProcessed = $processed;
            }

            if ($current->finished()) {
                break;
            }

            Sleep::sleep(5);
        }

        $bar->finish();
        $this->newLine(2);

        if (! is_file($outputPath)) {
            $summary = $excelBuilder->buildFromRun($runId);
            $this->renderSummary($summary);
        } else {
            $this->info("Excel generado correctamente en: {$outputPath}");
        }

        return self::SUCCESS;
    }

    private function handleRebuild(string $runId, EkoguiAuditExcelBuilderService $excelBuilder): int
    {
        $overrideOutput = $this->option('output');
        $overridePath = is_string($overrideOutput) && trim($overrideOutput) !== ''
            ? $this->resolveFilePath(trim($overrideOutput))
            : null;

        try {
            $summary = $excelBuilder->buildFromRun($runId, $overridePath);
        } catch (Throwable $e) {
            $this->error('No se pudo regenerar el Excel: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->renderSummary($summary);

        return self::SUCCESS;
    }

    private function resolveFilePath(string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }

        $cwdPath = getcwd().DIRECTORY_SEPARATOR.$path;
        if (is_file($cwdPath)) {
            return $cwdPath;
        }

        return base_path($path);
    }

    private function resolveOutputPath(string $inputPath, mixed $outputOption): string
    {
        if (is_string($outputOption) && trim($outputOption) !== '') {
            $trimmed = trim($outputOption);

            return str_starts_with($trimmed, DIRECTORY_SEPARATOR)
                ? $trimmed
                : base_path($trimmed);
        }

        $dir = dirname($inputPath);
        $baseName = pathinfo($inputPath, PATHINFO_FILENAME);

        return $dir.DIRECTORY_SEPARATOR.$baseName.' - RESULTADO RAMA.xlsx';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function renderSummary(array $summary): void
    {
        $this->info('Resumen de Auditoría EKOGUI vs Rama Judicial:');
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Excel generado', (string) ($summary['output_path'] ?? '')],
                ['Total filas Excel', (string) ($summary['total_excel_rows'] ?? 0)],
                ['Radicados únicos consultados', (string) ($summary['unique_radicados'] ?? 0)],
                ['Disponibles (públicos)', (string) ($summary['available'] ?? 0)],
                ['Privados', (string) ($summary['private'] ?? 0)],
                ['No encontrados', (string) ($summary['not_found'] ?? 0)],
                ['Fallidos (error técnico/WAF/proxy)', (string) ($summary['failed'] ?? 0)],
                ['Inválidos (≠ 23 dígitos)', (string) ($summary['invalid'] ?? 0)],
            ],
        );

        if (is_array($summary['verdicts'] ?? null)) {
            $verdictRows = [];
            foreach ($summary['verdicts'] as $label => $count) {
                $verdictRows[] = [(string) $label, (string) $count];
            }
            $this->table(['Comparación Sujetos', 'Filas'], $verdictRows);
        }
    }
}
