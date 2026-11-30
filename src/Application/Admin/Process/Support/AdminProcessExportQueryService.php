<?php

declare(strict_types=1);

namespace Src\Application\Admin\Process\Support;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Src\Application\Admin\Process\Data\AdminProcessExportData;
use Src\Application\Shared\Helpers\DateFormatHelper;
use Src\Application\Shared\Helpers\ProcessAlertLevelHelper;
use Src\Application\Shared\Helpers\ProcessSemaphoreHelper;
use Src\Application\Shared\Helpers\SamaiCourtNameHelper;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;
use Src\Domain\Process\Enums\ProcessLawyerRole;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Shared\Enums\SeverityColor;

readonly class AdminProcessExportQueryService
{
    /**
     * Yield Excel rows (without the # index) for the given admin process filters.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function yieldRows(AdminProcessExportData $filters): Generator
    {
        $chunkSize = max(1, (int) config('process-export.chunk_size', 100));
        $needsSubjects = $filters->needsSubjects();
        $processFilters = $filters->toProcessFilterData();

        $filteredIdsQuery = Process::query()
            ->filters($processFilters)
            ->select('processes.id');

        $processNumbers = Process::query()
            ->whereIn('processes.id', $filteredIdsQuery)
            ->select('processes.process_number')
            ->distinct()
            ->orderBy('processes.process_number')
            ->pluck('process_number');

        foreach ($processNumbers->chunk($chunkSize) as $chunk) {
            /** @var Collection<int, string> $chunk */
            $processes = Process::query()
                ->whereIn('processes.id', (clone $filteredIdsQuery))
                ->whereIn('processes.process_number', $chunk->all())
                ->with([
                    'organizations' => function ($query) use ($filters): void {
                        if ($filters->organization_id) {
                            $query->where('organizations.id', $filters->organization_id);
                        }
                    },
                    ...($needsSubjects ? ['subjects'] : []),
                ])
                ->orderedByLastActivityDate()
                ->get()
                ->groupBy('process_number');

            foreach ($chunk as $processNumber) {
                $instances = $processes->get($processNumber, collect());
                if ($instances->isEmpty()) {
                    continue;
                }

                yield $this->mapRadicadoRow($instances, $filters);
            }
        }
    }

    public function countRows(AdminProcessExportData $filters): int
    {
        return (int) $this->baseQuery($filters)
            ->selectRaw('COUNT(DISTINCT processes.process_number) as aggregate')
            ->value('aggregate');
    }

    /**
     * @return Builder<Process>
     */
    public function baseQuery(AdminProcessExportData $filters): Builder
    {
        return Process::query()->filters($filters->toProcessFilterData());
    }

    /**
     * @param  Collection<int, Process>  $instances
     * @return array<string, mixed>
     */
    private function mapRadicadoRow(Collection $instances, AdminProcessExportData $filters): array
    {
        /** @var Process $representative */
        $representative = $instances->first();
        $organization = $this->resolveRepresentativeOrganization($representative, $filters->organization_id);

        $organizationsLabel = $instances
            ->flatMap(fn (Process $process): Collection => $process->organizations)
            ->pluck('name')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->implode(', ');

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
            'Organización' => $organizationsLabel !== '' ? $organizationsLabel : null,
            'Despacho' => $court ?: null,
            'Clase de proceso' => $processClass ?: null,
            'Rol abogado' => $this->formatLawyerRole($lawyerRole),
            'Semáforo' => $semaphore,
            'Estado seguimiento' => $this->formatTrackingStatus($trackingStatus),
            'Estado judicial' => $this->formatJudicialStatus($representative->status),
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

    private function resolveRepresentativeOrganization(Process $process, ?string $organizationId): ?Organization
    {
        if (! $process->relationLoaded('organizations') || $process->organizations->isEmpty()) {
            return null;
        }

        if ($organizationId !== null) {
            $matched = $process->organizations->firstWhere('id', $organizationId);
            if ($matched instanceof Organization) {
                return $matched;
            }
        }

        return $process->organizations->first();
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

    private function formatJudicialStatus(?string $status): string
    {
        return match (mb_strtolower(trim((string) $status))) {
            'activo', 'active' => 'Activo',
            'inactivo', 'inactive' => 'Inactivo',
            'pending' => 'Pendiente',
            'closed', 'cerrado' => 'Cerrado',
            default => $status ? ucfirst($status) : '—',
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
