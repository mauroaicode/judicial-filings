<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Support;

use Generator;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\Shared\Data\ProcessFilterData;
use Src\Application\Shared\Helpers\DateFormatHelper;
use Src\Application\Shared\Helpers\ProcessAlertLevelHelper;
use Src\Application\Shared\Helpers\ProcessNumberFormatHelper;
use Src\Application\Shared\Helpers\ProcessRepresentativeSeverityFilter;
use Src\Application\Shared\Helpers\ProcessSemaphoreHelper;
use Src\Application\Shared\Helpers\SamaiCourtNameHelper;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;
use Src\Domain\Process\Enums\ProcessLawyerRole;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Shared\Enums\SeverityColor;

readonly class AppUserProcessExportQueryService
{
    /**
     * Yield Excel rows (without the # index) for the authenticated organization's filtered processes.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function yieldRows(string $organizationId, AppUserProcessExportData $filters): Generator
    {
        foreach ($this->yieldGroupedInstances($organizationId, $filters) as $instances) {
            yield $this->mapRadicadoRow($instances, $organizationId, $filters);
        }
    }

    /**
     * Yield structured PDF rows for the authenticated organization's filtered processes.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function yieldPdfRows(string $organizationId, AppUserProcessExportData $filters): Generator
    {
        foreach ($this->yieldGroupedInstances($organizationId, $filters) as $instances) {
            yield $this->mapPdfRadicadoRow($instances, $organizationId, $filters);
        }
    }

    /**
     * @return Generator<int, Collection<int, Process>>
     */
    private function yieldGroupedInstances(string $organizationId, AppUserProcessExportData $filters): Generator
    {
        $chunkSize = max(1, (int) config('process-export.chunk_size', 100));
        $needsSubjects = $filters->needsSubjects();
        $processFilters = $filters->toProcessFilterData();
        $nonPivotFilters = $this->withoutPivotFilters($processFilters);

        $processNumbers = $this->baseQuery($organizationId, $filters)
            ->select('processes.process_number')
            ->distinct()
            ->orderBy('processes.process_number')
            ->pluck('process_number');

        foreach ($processNumbers->chunk($chunkSize) as $chunk) {
            /** @var Collection<int, string> $chunk */
            $processes = Process::query()
                ->whereIn('process_number', $chunk->all())
                ->whereHas('organizations', function (QueryBuilder $query) use ($organizationId, $processFilters): void {
                    $this->applyOrganizationPivotFilters($query, $organizationId, $processFilters);
                })
                ->filters($nonPivotFilters)
                ->with([
                    'organizations' => fn ($query) => $query->where('organizations.id', $organizationId),
                    ...($needsSubjects ? ['subjects'] : []),
                ])
                ->orderedByLastActivityDate()
                ->get()
                ->groupBy('process_number');

            foreach ($chunk as $processNumber) {
                $instances = $processes->get($processNumber, collect())->values();
                if ($instances->isEmpty()) {
                    continue;
                }

                yield $instances;
            }
        }
    }

    public function countRows(string $organizationId, AppUserProcessExportData $filters): int
    {
        return (int) $this->baseQuery($organizationId, $filters)
            ->selectRaw('COUNT(DISTINCT processes.process_number) as aggregate')
            ->value('aggregate');
    }

    /**
     * @return Builder<Process>
     */
    public function baseQuery(string $organizationId, AppUserProcessExportData $filters): Builder
    {
        $processFilters = $filters->toProcessFilterData();
        $nonPivotFilters = $this->withoutPivotFilters($processFilters);

        $query = Process::query()
            ->whereHas('organizations', function (QueryBuilder $query) use ($organizationId, $processFilters): void {
                $this->applyOrganizationPivotFilters($query, $organizationId, $processFilters);
            })
            ->filters($nonPivotFilters);

        if ($processFilters->severity_color) {
            ProcessRepresentativeSeverityFilter::apply($query, $organizationId, $processFilters->severity_color);
        }

        return $query;
    }

    private function withoutPivotFilters(ProcessFilterData $filters): ProcessFilterData
    {
        $nonPivotFilters = clone $filters;
        $nonPivotFilters->lawyer_role = null;
        $nonPivotFilters->severity_color = null;
        $nonPivotFilters->status = null;

        return $nonPivotFilters;
    }

    private function applyOrganizationPivotFilters(
        QueryBuilder $query,
        string $organizationId,
        ProcessFilterData $filters,
    ): void {
        $query->where('organizations.id', $organizationId);

        if ($filters->status) {
            $statusEnum = OrganizationProcessStatus::tryFrom($filters->status);
            if ($statusEnum instanceof OrganizationProcessStatus) {
                if ($statusEnum === OrganizationProcessStatus::SUSPENDED) {
                    $query->whereIn('organization_processes.status', OrganizationProcessStatus::pausedValues());
                } else {
                    $query->where('organization_processes.status', $statusEnum->value);
                }
            }
        }

        if ($filters->lawyer_role) {
            if ($filters->lawyer_role === 'none') {
                $query->whereNull('organization_processes.lawyer_role');
            } else {
                $query->where('organization_processes.lawyer_role', $filters->lawyer_role);
            }
        }
    }

    /**
     * @param  Collection<int, Process>  $instances
     * @return array<string, mixed>
     */
    private function mapRadicadoRow(
        Collection $instances,
        string $organizationId,
        AppUserProcessExportData $filters,
    ): array {
        /** @var Process $representative */
        $representative = $instances
            ->sortByDesc(fn (Process $process): int => $process->last_activity_date?->getTimestamp() ?? 0)
            ->first();

        /** @var Organization|null $organization */
        $organization = $representative->organizations->firstWhere('id', $organizationId);

        $court = $instances
            ->map(fn (Process $process): string => SamaiCourtNameHelper::forDisplay($process->court))
            ->filter()
            ->sort()
            ->last();

        $processClass = $instances
            ->map(fn (Process $process): string => mb_strtoupper(trim((string) $process->process_class)))
            ->filter()
            ->sort()
            ->last();

        $lawyerRole = $this->resolveLawyerRole($organization);
        $trackingStatus = OrganizationProcessStatus::fromPivot($organization?->pivot);
        $semaphore = $this->formatSemaphore($representative, $organization, $trackingStatus, $lawyerRole);

        $row = [
            'Número de radicado' => (string) $representative->process_number,
            'Despacho' => $court ?: null,
            'Clase de proceso' => $processClass ?: null,
            'Rol abogado' => $this->formatLawyerRole($lawyerRole),
            'Semáforo' => $semaphore,
            'Estado' => $this->formatTrackingStatus($trackingStatus),
            'Última actuación' => $representative->last_activity_date
                ? DateFormatHelper::formatDate($representative->last_activity_date)
                : null,
        ];

        if ($filters->needsSubjects()) {
            $subjects = $instances
                ->flatMap(fn (Process $process): Collection => $process->subjects)
                ->unique('id')
                ->values();

            if ($filters->include_plaintiffs) {
                $row['Demandante'] = $this->formatSubjectGroup($subjects, ProcessSubject::TYPE_PLAINTIFF);
            }

            if ($filters->include_defendants) {
                $row['Demandado'] = $this->formatSubjectGroup($subjects, ProcessSubject::TYPE_DEFENDANT);
            }

            if ($filters->include_other_subjects) {
                $row['Otros sujetos'] = $this->formatOtherSubjects($subjects);
            }
        }

        return $row;
    }

    /**
     * @param  Collection<int, Process>  $instances
     * @return array<string, mixed>
     */
    private function mapPdfRadicadoRow(
        Collection $instances,
        string $organizationId,
        AppUserProcessExportData $filters,
    ): array {
        /** @var Process $representative */
        $representative = $instances
            ->sortByDesc(fn (Process $process): int => $process->last_activity_date?->getTimestamp() ?? 0)
            ->first();

        /** @var Organization|null $organization */
        $organization = $representative->organizations->firstWhere('id', $organizationId);

        $court = $instances
            ->map(fn (Process $process): string => SamaiCourtNameHelper::forDisplay($process->court))
            ->filter()
            ->sort()
            ->last();

        $processClass = $instances
            ->map(fn (Process $process): string => mb_strtoupper(trim((string) $process->process_class)))
            ->filter()
            ->sort()
            ->last();

        $lawyerRole = $this->resolveLawyerRole($organization);
        $trackingStatus = OrganizationProcessStatus::fromPivot($organization?->pivot);
        [$semaphoreKey, $semaphoreLabel] = $this->resolvePdfSemaphore($representative, $organization, $trackingStatus, $lawyerRole);

        $row = [
            'process_number' => (string) $representative->process_number,
            'process_number_formatted' => ProcessNumberFormatHelper::display($representative->process_number, (string) $representative->process_number),
            'court' => $court ?: null,
            'process_class' => $processClass ?: null,
            'lawyer_role' => $this->formatLawyerRole($lawyerRole),
            'semaphore_key' => $semaphoreKey,
            'semaphore_label' => $semaphoreLabel,
            'status' => $trackingStatus->value,
            'status_label' => $this->formatTrackingStatus($trackingStatus),
            'last_activity_date' => $representative->last_activity_date
                ? DateFormatHelper::formatDate($representative->last_activity_date)
                : null,
            'plaintiff' => null,
            'defendant' => null,
            'other_subjects' => null,
        ];

        if ($filters->needsSubjects()) {
            $subjects = $instances
                ->flatMap(fn (Process $process): Collection => $process->subjects)
                ->unique('id')
                ->values();

            if ($filters->include_plaintiffs) {
                $row['plaintiff'] = $this->formatSubjectGroup($subjects, ProcessSubject::TYPE_PLAINTIFF);
            }

            if ($filters->include_defendants) {
                $row['defendant'] = $this->formatSubjectGroup($subjects, ProcessSubject::TYPE_DEFENDANT);
            }

            if ($filters->include_other_subjects) {
                $row['other_subjects'] = $this->formatOtherSubjects($subjects);
            }
        }

        return $row;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolvePdfSemaphore(
        Process $process,
        ?Organization $organization,
        OrganizationProcessStatus $trackingStatus,
        ?ProcessLawyerRole $lawyerRole,
    ): array {
        if ($trackingStatus === OrganizationProcessStatus::INACTIVE) {
            return ['inactive', __('process.processes_list_pdf_semaphore_inactive')];
        }

        $semaphoreState = ProcessSemaphoreHelper::resolve($trackingStatus);
        if ($semaphoreState['paused']) {
            return ['paused', __('process.processes_list_pdf_semaphore_paused')];
        }

        $calculated = ProcessAlertLevelHelper::resolve(
            $organization?->pivot?->inactivity_alert_level,
            $process->last_activity_date,
            $lawyerRole,
        );

        $alertLevel = ProcessSemaphoreHelper::resolveAlertLevel($trackingStatus, $calculated);

        return match ($alertLevel) {
            SeverityColor::RED->value => ['red', __('process.processes_list_pdf_semaphore_red')],
            SeverityColor::YELLOW->value => ['yellow', __('process.processes_list_pdf_semaphore_yellow')],
            SeverityColor::GREEN->value => ['green', __('process.processes_list_pdf_semaphore_green')],
            default => ['none', __('process.processes_list_pdf_semaphore_none')],
        };
    }

    private function resolveLawyerRole(?Organization $organization): ?ProcessLawyerRole
    {
        $role = $organization?->pivot?->lawyer_role;

        if ($role instanceof ProcessLawyerRole) {
            return $role;
        }

        return is_string($role) ? ProcessLawyerRole::tryFrom($role) : null;
    }

    private function formatLawyerRole(?ProcessLawyerRole $role): ?string
    {
        return match ($role) {
            ProcessLawyerRole::PLAINTIFF => 'Demandante',
            ProcessLawyerRole::DEFENDANT => 'Demandado',
            default => null,
        };
    }

    private function formatSemaphore(
        Process $process,
        ?Organization $organization,
        OrganizationProcessStatus $trackingStatus,
        ?ProcessLawyerRole $lawyerRole,
    ): string {
        if ($trackingStatus === OrganizationProcessStatus::INACTIVE) {
            return 'Inactivo';
        }

        $semaphoreState = ProcessSemaphoreHelper::resolve($trackingStatus);
        if ($semaphoreState['paused']) {
            return 'Pausado ('.$this->formatTrackingStatus($trackingStatus).')';
        }

        $calculated = ProcessAlertLevelHelper::resolve(
            $organization?->pivot?->inactivity_alert_level,
            $process->last_activity_date,
            $lawyerRole,
        );

        $alertLevel = ProcessSemaphoreHelper::resolveAlertLevel($trackingStatus, $calculated);

        return match ($alertLevel) {
            SeverityColor::RED->value => 'Rojo',
            SeverityColor::YELLOW->value => 'Amarillo',
            SeverityColor::GREEN->value => 'Verde',
            default => 'Sin color',
        };
    }

    private function formatTrackingStatus(OrganizationProcessStatus $status): string
    {
        return match ($status) {
            OrganizationProcessStatus::ACTIVE => 'Activo',
            OrganizationProcessStatus::INACTIVE => 'Inactivo',
            OrganizationProcessStatus::PENDING_HEARING => 'Pendiente de Audiencia',
            OrganizationProcessStatus::SUSPENDED_INSOLVENCY => 'Suspendido por Insolvencia',
            OrganizationProcessStatus::SUSPENDED_PAYMENT_AGREEMENT => 'Suspendido por Acuerdo de Pago',
            OrganizationProcessStatus::SUSPENDED => 'Suspendido',
        };
    }

    /**
     * @param  Collection<int, ProcessSubject>  $subjects
     */
    private function formatSubjectGroup(Collection $subjects, string $type): ?string
    {
        /** @var list<string> $names */
        $names = $subjects
            ->filter(fn (ProcessSubject $subject): bool => mb_strtoupper(trim($subject->subject_type)) === mb_strtoupper($type))
            ->map(fn (ProcessSubject $subject): string => mb_strtoupper(trim($subject->name_or_business_name)))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $this->formatNameList($names);
    }

    /**
     * @param  Collection<int, ProcessSubject>  $subjects
     */
    private function formatOtherSubjects(Collection $subjects): ?string
    {
        $excluded = [
            mb_strtoupper(ProcessSubject::TYPE_PLAINTIFF),
            mb_strtoupper(ProcessSubject::TYPE_DEFENDANT),
            '',
        ];

        /** @var list<string> $names */
        $names = $subjects
            ->filter(function (ProcessSubject $subject) use ($excluded): bool {
                $type = mb_strtoupper(trim((string) $subject->subject_type));

                return ! in_array($type, $excluded, true);
            })
            ->map(fn (ProcessSubject $subject): string => mb_strtoupper(trim($subject->name_or_business_name)))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $this->formatNameList($names);
    }

    /**
     * @param  list<string>  $names
     */
    private function formatNameList(array $names): ?string
    {
        $count = count($names);

        if ($count === 0) {
            return null;
        }

        $first = $names[0];

        if ($count === 1) {
            return $first;
        }

        return $first.' (+'.($count - 1).')';
    }
}
