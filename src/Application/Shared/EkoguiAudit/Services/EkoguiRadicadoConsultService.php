<?php

declare(strict_types=1);

namespace Src\Application\Shared\EkoguiAudit\Services;

use Src\Application\Shared\Exceptions\ApiEmptyProcessesException;
use Src\Application\Shared\Exceptions\ApiForbiddenOrRateLimitException;
use Src\Application\Shared\Exceptions\ApiProxyFailureException;
use Src\Application\Shared\Services\JudicialBranchConsultService;
use Src\Application\Shared\Traits\MapsJudicialSujetoTrait;
use Src\Application\Shared\Traits\ParseDateTrait;
use Throwable;

class EkoguiRadicadoConsultService
{
    use MapsJudicialSujetoTrait;
    use ParseDateTrait;

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_PRIVATE = 'private';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_FAILED = 'failed';

    public const STATUS_INVALID = 'invalid';

    public function __construct(
        private readonly JudicialBranchConsultService $judicialService,
    ) {}

    /**
     * Consulta un radicado en la API de la Rama Judicial obteniendo:
     * 1. Listado inicial (radicación, fecha, despacho, sujetos resumen, instancias).
     * 2. Pestaña "Datos del Proceso" (Detalle).
     * 3. Pestaña "Sujetos Procesales" (Sujetos).
     *
     * Relanza ApiForbiddenOrRateLimitException y ApiProxyFailureException para que
     * el Job en Horizon (o el ejecutor síncrono) gestione reintentos con rotación de proxy.
     *
     * @return array<string, mixed>
     *
     * @throws ApiForbiddenOrRateLimitException
     * @throws ApiProxyFailureException
     */
    public function consult(string $radicado): array
    {
        $this->judicialService->withSeed($radicado);

        try {
            $listResponse = $this->judicialService->fetchProcesses($radicado);
        } catch (ApiEmptyProcessesException) {
            return [
                'radicado' => $radicado,
                'status' => self::STATUS_NOT_FOUND,
                'error_reason' => 'No encontrado en Rama Judicial (sin resultados)',
                'consulted_at' => now()->toIso8601String(),
                'instances' => [],
            ];
        } catch (ApiForbiddenOrRateLimitException|ApiProxyFailureException $e) {
            throw $e;
        } catch (Throwable $e) {
            return [
                'radicado' => $radicado,
                'status' => self::STATUS_FAILED,
                'error_reason' => 'Error inesperado consultando listado: '.$e->getMessage(),
                'consulted_at' => now()->toIso8601String(),
                'instances' => [],
            ];
        }

        if (! $listResponse->isSuccessful || ! is_array($listResponse->data) || $listResponse->data === []) {
            return [
                'radicado' => $radicado,
                'status' => self::STATUS_FAILED,
                'error_reason' => 'La API de Rama Judicial no devolvió una respuesta exitosa en el listado',
                'consulted_at' => now()->toIso8601String(),
                'instances' => [],
            ];
        }

        $instances = [];
        $hasPublicInstance = false;

        foreach ($listResponse->data as $rawProcess) {
            if (! is_array($rawProcess)) {
                continue;
            }

            $processId = (int) ($rawProcess['idProceso'] ?? 0);
            $isPrivate = (bool) ($rawProcess['esPrivado'] ?? false);

            $detailData = [];
            $detailFetched = false;
            $detailError = null;
            $subjects = [];
            $subjectsFetched = false;
            $subjectsError = null;

            if (! $isPrivate && $processId > 0) {
                $detailResponse = $this->judicialService->fetchDetailProcess($processId);
                if ($detailResponse->isSuccessful && is_array($detailResponse->data) && $detailResponse->data !== []) {
                    $detailData = $detailResponse->data;
                    $detailFetched = true;
                    if (array_key_exists('esPrivado', $detailData)) {
                        $isPrivate = (bool) $detailData['esPrivado'];
                    }
                } else {
                    $detailError = 'No se pudo obtener detalle del proceso';
                }

                if (! $isPrivate) {
                    $subjectsResponse = $this->judicialService->fetchSubjectsByProcess($processId);
                    if ($subjectsResponse->isSuccessful && is_array($subjectsResponse->data)) {
                        $subjectsFetched = true;
                        $subjects = $this->mapSubjects($subjectsResponse->data);
                    } else {
                        $subjectsError = 'No se pudieron obtener sujetos procesales';
                    }
                }
            }

            if (! $isPrivate) {
                $hasPublicInstance = true;
            }

            $instances[] = [
                'process_id' => $processId > 0 ? $processId : null,
                'process_number' => (string) ($detailData['llaveProceso'] ?? $rawProcess['llaveProceso'] ?? $radicado),
                'process_date' => $this->parseDate($detailData['fechaProceso'] ?? $rawProcess['fechaProceso'] ?? null),
                'last_activity_date' => $this->parseDate($detailData['fechaUltimaActuacion'] ?? $rawProcess['fechaUltimaActuacion'] ?? null),
                'court' => $this->nullableString($detailData['despacho'] ?? $rawProcess['despacho'] ?? null),
                'department' => $this->nullableString($detailData['departamento'] ?? $rawProcess['departamento'] ?? null),
                'speaker' => $this->nullableString($detailData['ponente'] ?? $rawProcess['ponente'] ?? null),
                'process_type' => $this->nullableString($detailData['tipoProceso'] ?? null),
                'process_class' => $this->nullableString($detailData['claseProceso'] ?? null),
                'subclass_process' => $this->nullableString($detailData['subclaseProceso'] ?? null),
                'resource' => $this->nullableString($detailData['recurso'] ?? null),
                'location' => $this->nullableString($detailData['ubicacion'] ?? null),
                'filing_content' => $this->nullableString($detailData['contenidoRadicacion'] ?? null),
                'is_private' => $isPrivate,
                'list_subjects_summary' => $this->nullableString($detailData['sujetosProcesales'] ?? $rawProcess['sujetosProcesales'] ?? null),
                'subjects' => $subjects,
                'detail_fetched' => $detailFetched,
                'detail_error' => $detailError,
                'subjects_fetched' => $subjectsFetched,
                'subjects_error' => $subjectsError,
            ];
        }

        if ($instances === []) {
            return [
                'radicado' => $radicado,
                'status' => self::STATUS_NOT_FOUND,
                'error_reason' => 'No encontrado en Rama Judicial (sin instancias válidas)',
                'consulted_at' => now()->toIso8601String(),
                'instances' => [],
            ];
        }

        return [
            'radicado' => $radicado,
            'status' => $hasPublicInstance ? self::STATUS_AVAILABLE : self::STATUS_PRIVATE,
            'error_reason' => $hasPublicInstance ? null : 'Proceso privado en Rama Judicial (consulta restringida)',
            'consulted_at' => now()->toIso8601String(),
            'instances' => $instances,
        ];
    }

    /**
     * @param  array<int, mixed>  $rawSubjects
     * @return list<array{
     *     subject_registration_id: int,
     *     subject_type: string,
     *     raw_subject_type: string,
     *     is_cited: bool,
     *     identification: string|null,
     *     name_or_business_name: string
     * }>
     */
    private function mapSubjects(array $rawSubjects): array
    {
        $mapped = [];
        $seen = [];

        foreach ($rawSubjects as $rawSubject) {
            if (! is_array($rawSubject)) {
                continue;
            }

            $attrs = $this->mapApiSujetoToAttributes($rawSubject);
            $name = trim($attrs['name_or_business_name']);
            if ($name === '' || $name === '---') {
                continue;
            }

            $dedupKey = mb_strtoupper($attrs['subject_type']).'|'.mb_strtoupper($name).'|'.mb_strtoupper((string) ($attrs['identification'] ?? ''));
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $mapped[] = [
                'subject_registration_id' => $attrs['subject_registration_id'],
                'subject_type' => $attrs['subject_type'],
                'raw_subject_type' => trim((string) ($rawSubject['tipoSujeto'] ?? '')),
                'is_cited' => $attrs['is_cited'],
                'identification' => $attrs['identification'] !== null && trim($attrs['identification']) !== '' ? trim($attrs['identification']) : null,
                'name_or_business_name' => $name,
            ];
        }

        return $mapped;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
