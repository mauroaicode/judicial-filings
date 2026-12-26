<?php

declare(strict_types=1);

namespace Src\Domain\Process\QueryBuilders;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Src\Application\Shared\Data\ProcessFilterData;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;
use Src\Domain\Process\Enums\ManualRegistrationRequestStatus;
use Src\Domain\Process\Enums\ProcessDataSourceSlug;
use Src\Domain\Process\Enums\ProcessStatus;
use Src\Domain\Process\Models\Process;
use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * @extends BaseQueryBuilder<Process>
 */
class ProcessQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filter processes by process number.
     *
     * @return $this
     */
    public function whereProcessNumber(string $processNumber): self
    {
        return $this->where('process_number', $processNumber);
    }

    /**
     * Filter processes by process ID (API ID).
     *
     * @return $this
     */
    public function whereProcessId(int $processId): self
    {
        return $this->where('process_id', $processId);
    }

    /**
     * Filter processes that belong to an organization.
     *
     * @return $this
     */
    public function whereOrganization(string $organizationId): self
    {
        return $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($organizationId): void {
            $query->where('organizations.id', $organizationId);
        });
    }

    /**
     * Filter active processes for a specific organization.
     *
     * @return $this
     */
    public function whereActiveForOrganization(string $organizationId): self
    {
        return $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($organizationId): void {
            $query->where('organization_processes.organization_id', $organizationId)
                ->where('organization_processes.is_active', true);
        });
    }

    /**
     * Case numbers (radicados) with at least one active organization_process link (daily or manual judicial-branch sync).
     *
     * @return $this
     */
    public function forJudicialDailySync(?string $radicadoFilter = null): self
    {
        $this->joinActiveOrganizationTracking();

        // Incluye placeholders (process_id null) de altas manuales por canal Rama:
        // SyncProcessJob → discoverNewProcesses reclama el idProceso cuando el Portal lo publique.
        $this->join('process_data_sources', 'processes.process_data_source_id', '=', 'process_data_sources.id')
            ->where('process_data_sources.slug', ProcessDataSourceSlug::JudicialBranch->value)
            ->where('processes.is_manual_sync', false);

        if ($radicadoFilter !== null && $radicadoFilter !== '') {
            $this->where('processes.process_number', $radicadoFilter);
        }

        $this->distinct()->select('processes.process_number');

        return $this;
    }

    /**
     * Radicados de Rama Judicial activos para una organización.
     * Incluye procesos compartidos con otras organizaciones.
     *
     * @return $this
     */
    public function forJudicialDailySyncOfOrganization(string $organizationId, ?string $radicadoFilter = null): self
    {
        $this->forJudicialDailySync($radicadoFilter);
        $this->where('organization_processes.organization_id', $organizationId);

        return $this;
    }

    /**
     * Procesos de Rama Judicial que quedaron "atrapados" como privados
     * sin haber sido migrados a SAMAI todavía.
     *
     * Condiciones:
     *  - Fuente = Rama Judicial
     *  - is_private = true
     *  - became_private_at NOT NULL  (se registró la transición)
     *  - Todavía NO existe un registro equivalente en SAMAI (mismo process_number con samai_corporacion)
     *  - Al menos una organización activa (vale la pena el reintento)
     *
     * Se usa con backoff por niveles:
     *  Nivel 1: became_private_at entre 1 y 3 días
     *  Nivel 2: became_private_at entre 3 y 7 días
     *  Nivel 3: became_private_at > 7 días (reintento final antes de rendirse)
     *
     * @return $this
     */
    public function forPendingPrivateMigration(): self
    {
        $this->joinActiveOrganizationTracking();

        $this->join('process_data_sources', 'processes.process_data_source_id', '=', 'process_data_sources.id')
            ->where('process_data_sources.slug', ProcessDataSourceSlug::JudicialBranch->value)
            ->where('processes.is_private', true)
            ->whereNotNull('processes.became_private_at');

        // Excluir radicados que ya tienen al menos una instancia migrada a SAMAI.
        $this->whereNotExists(function ($sub): void {
            $sub->from('processes as p2')
                ->join('process_data_sources as pds2', 'p2.process_data_source_id', '=', 'pds2.id')
                ->where('pds2.slug', ProcessDataSourceSlug::Samai->value)
                ->whereNotNull('p2.samai_corporacion')
                ->whereColumn('p2.process_number', 'processes.process_number');
        });

        $this->distinct()->select('processes.process_number', 'processes.became_private_at');

        return $this;
    }

    /**
     * Radicados SAMAI con al menos un organization_process activo (cron diario SAMAI).
     *
     * @return $this
     */
    public function forSamaiDailySync(?string $radicadoFilter = null): self
    {
        $this->joinActiveOrganizationTracking();

        $this->join('process_data_sources', 'processes.process_data_source_id', '=', 'process_data_sources.id')
            ->where('process_data_sources.slug', ProcessDataSourceSlug::Samai->value)
            ->whereNotNull('processes.samai_corporacion')
            ->where('processes.is_manual_sync', false);

        if ($radicadoFilter !== null && $radicadoFilter !== '') {
            $this->where('processes.process_number', $radicadoFilter);
        }

        $this->distinct()->select('processes.process_number');

        return $this;
    }

    /**
     * Al menos un vínculo org↔proceso activo en una organización activa.
     * Evita sync/migración para orgs desactivadas (aunque el pivot siga is_active).
     *
     * @return $this
     */
    private function joinActiveOrganizationTracking(): self
    {
        $this->join('organization_processes', 'processes.id', '=', 'organization_processes.process_id')
            ->where('organization_processes.is_active', true)
            ->whereNull('organization_processes.deleted_at')
            ->join('organizations', 'organization_processes.organization_id', '=', 'organizations.id')
            ->where('organizations.is_active', true)
            ->where('organizations.is_process_tracking_enabled', true);

        return $this;
    }

    /**
     * Filter processes by process number (LIKE search).
     *
     * @return $this
     */
    public function whereProcessNumberLike(string $processNumber): self
    {
        return $this->where('process_number', 'LIKE', "%{$processNumber}%");
    }

    /**
     * Filter processes by court (LIKE search).
     *
     * @return $this
     */
    public function whereCourtLike(string $court): self
    {
        return $this->where('court', 'LIKE', "%{$court}%");
    }

    /**
     * Judicial case state on the master record (processes.status): in progress / active.
     *
     * @return $this
     */
    public function whereJudiciallyActive(): self
    {
        $this->whereIn('status', ['activo', ProcessStatus::ACTIVE->value]);

        return $this;
    }

    /**
     * Judicial case state inactive or archived on the master record (no open proceedings).
     *
     * @return $this
     */
    public function whereJudiciallyInactive(): self
    {
        $this->whereIn('status', ['inactivo', ProcessStatus::INACTIVE->value]);

        return $this;
    }

    /**
     * Include actions relationship.
     *
     * @return $this
     */
    public function withActions(): self
    {
        return $this->with('actions');
    }

    /**
     * Include subjects relationship with priority order.
     *
     * @return $this
     */
    public function withSubjects(): self
    {
        return $this->with(['subjects' => fn ($q) => $q->orderedByPriority()]);
    }

    /**
     * Include all relationships.
     *
     * @return $this
     */
    public function withRelations(): self
    {
        return $this->with(['actions', 'subjects', 'organizations']);
    }

    /**
     * Order processes by created_at (most recent first).
     *
     * @return $this
     */
    public function orderedByCreatedAt(): self
    {
        return $this->latest('created_at');
    }

    /**
     * Order processes by earliest organization registration date (most recent first).
     * Used for admin views where we want to see all processes ordered by when they were first registered.
     *
     * @return $this
     */
    public function orderedByRegistrationDate(): self
    {
        $this->orderByRaw('(
            SELECT COALESCE(MIN(organization_processes.created_at), processes.created_at)
            FROM organization_processes
            WHERE organization_processes.process_id = processes.id
              AND organization_processes.deleted_at IS NULL
        ) DESC');

        return $this;
    }

    /**
     * Order processes by the registration date of a specific organization.
     *
     * @return $this
     */
    public function orderByOrganizationRegistration(string $organizationId, string $direction = 'desc'): self
    {
        $this->orderBy(
            \Src\Domain\OrganizationProcess\Models\OrganizationProcess::query()->select('created_at')
                ->whereColumn('process_id', 'processes.id')
                ->where('organization_id', $organizationId)
                ->limit(1),
            $direction
        );

        return $this;
    }

    /**
     * Order processes by process_date (most recent first).
     *
     * @return $this
     */
    public function orderedByProcessDate(): self
    {
        return $this->latest('process_date');
    }

    /**
     * Order processes by last_api_update (most recent first).
     *
     * @return $this
     */
    public function orderedByLastApiUpdate(): self
    {
        return $this->latest('last_api_update');
    }

    /**
     * Order processes by last_activity_date (most recent first).
     *
     * @return $this
     */
    public function orderedByLastActivityDate(): self
    {
        return $this->latest('last_activity_date');
    }

    /**
     * Apply filters to the process query.
     *
     * @param  ProcessFilterData  $data  The filtering criteria.
     * @return $this
     */
    public function filters(ProcessFilterData $data): static
    {
        $this->applyProcessNumberFilter($data->process_number);
        $this->applyCourtFilter($data->court);
        $this->applyProcessClassFilter($data->process_class);
        $this->applyPlaintiffFilter($data->plaintiff);
        $this->applyDefendantFilter($data->defendant);
        $this->applyOtherSubjectsFilter($data->other_subjects);
        $this->applyOrganizationFilter($data->organization);
        $this->applyOrganizationIdFilter($data->organization_id);
        $this->applyCreatedAtFilter($data->created_at, $data->created_at_from, $data->created_at_to);
        $this->applyProcessDateFilter($data->process_date, $data->process_date_from, $data->process_date_to);
        $this->applyLastApiUpdateFilter($data->last_api_update_from, $data->last_api_update_to);
        $this->applyStatusFilter($data->status, $data->status_on_process_table, $data->organization_id);
        $this->applyHasMultipleInstancesFilter($data->has_multiple_instances);
        $this->applyPrivacyFilter($data->privacy);
        $this->applyAltaManualFilter($data->alta_manual);
        $this->applyRemovedFromJudicialBranchFilter($data->removed_from_judicial_branch);
        $this->applyRoleFilter($data->lawyer_role);
        $this->applySeverityColorFilter($data->severity_color);

        return $this;
    }

    /**
     * Apply process number filter.
     */
    private function applyProcessNumberFilter(?string $processNumber): void
    {
        if (! $processNumber) {
            return;
        }

        $this->where('process_number', 'LIKE', "%{$processNumber}%");
    }

    /**
     * Apply court filter.
     */
    private function applyCourtFilter(?string $court): void
    {
        if (! $court) {
            return;
        }

        $this->where('court', 'LIKE', "%{$court}%");
    }

    /**
     * Apply process class filter (each word must appear, order-independent).
     */
    private function applyProcessClassFilter(?string $processClass): void
    {
        if (! $processClass) {
            return;
        }

        $this->applyColumnContainsAllTokens('process_class', $processClass);
    }

    /**
     * Apply plaintiff filter (searches in subjects by name tokens or identification).
     */
    private function applyPlaintiffFilter(?string $plaintiff): void
    {
        $this->applySubjectNameFilter('Demandante', $plaintiff);
    }

    /**
     * Apply defendant filter (searches in subjects by name tokens or identification).
     */
    private function applyDefendantFilter(?string $defendant): void
    {
        $this->applySubjectNameFilter('Demandado', $defendant);
    }

    /**
     * Apply other-subjects filter (subjects that are neither plaintiff nor defendant).
     * Matches encrypted subject names through HMAC-SHA256 word token blind indexes or exact identification hash.
     */
    private function applyOtherSubjectsFilter(?string $term): void
    {
        if ($term === null || trim($term) === '') {
            return;
        }

        $trimmed = trim($term);
        $tokenHashes = BlindIndex::searchTokens($trimmed);
        $identificationHash = BlindIndex::document($trimmed);

        $this->whereHas('subjects', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($tokenHashes, $identificationHash): void {
            $query->whereRaw("UPPER(subject_type) NOT LIKE '%DEMANDANTE%'")
                ->whereRaw("UPPER(subject_type) NOT LIKE '%DEMANDADO%'")
                ->where(function (\Illuminate\Contracts\Database\Query\Builder $subQuery) use ($tokenHashes, $identificationHash): void {
                    if ($tokenHashes !== []) {
                        $subQuery->where(function (\Illuminate\Contracts\Database\Query\Builder $nameQuery) use ($tokenHashes): void {
                            $this->applySubjectTokenHashes($nameQuery, $tokenHashes);
                        })->orWhere('identification_hash', $identificationHash);
                    } else {
                        $subQuery->where('identification_hash', $identificationHash);
                    }
                });
        });
    }

    /**
     * Apply organization filter (each word must appear in the name, order-independent).
     */
    private function applyOrganizationFilter(?string $organization): void
    {
        $tokens = $this->searchTokens($organization);
        if ($tokens === []) {
            return;
        }

        $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($tokens): void {
            $this->applyTokensToQueryColumn($query, 'organizations.name', $tokens);
        });
    }

    /**
     * Filter by process subject name/identification.
     * Matches encrypted subject names through HMAC-SHA256 word token blind indexes or exact identification hash.
     */
    private function applySubjectNameFilter(string $subjectType, ?string $term): void
    {
        if ($term === null || trim($term) === '') {
            return;
        }

        $trimmed = trim($term);
        $tokenHashes = BlindIndex::searchTokens($trimmed);
        $identificationHash = BlindIndex::document($trimmed);

        $this->whereHas('subjects', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($subjectType, $tokenHashes, $identificationHash): void {
            $query->where('subject_type', $subjectType)
                ->where(function (\Illuminate\Contracts\Database\Query\Builder $subQuery) use ($tokenHashes, $identificationHash): void {
                    if ($tokenHashes !== []) {
                        $subQuery->where(function (\Illuminate\Contracts\Database\Query\Builder $nameQuery) use ($tokenHashes): void {
                            $this->applySubjectTokenHashes($nameQuery, $tokenHashes);
                        })->orWhere('identification_hash', $identificationHash);
                    } else {
                        $subQuery->where('identification_hash', $identificationHash);
                    }
                });
        });
    }

    /**
     * @param  list<string>  $tokenHashes
     */
    private function applySubjectTokenHashes(\Illuminate\Contracts\Database\Query\Builder $query, array $tokenHashes): void
    {
        foreach ($tokenHashes as $tokenHash) {
            $query->whereExists(function (\Illuminate\Database\Query\Builder $existsQuery) use ($tokenHash): void {
                $existsQuery->select(DB::raw(1))
                    ->from('process_subject_search_tokens')
                    ->whereColumn('process_subject_search_tokens.process_subject_id', 'process_subjects.id')
                    ->where('process_subject_search_tokens.token_hash', $tokenHash);
            });
        }
    }

    /**
     * Apply AND of LIKE %token% constraints on a column of this query builder.
     */
    private function applyColumnContainsAllTokens(string $column, string $term): void
    {
        $tokens = $this->searchTokens($term);
        if ($tokens === []) {
            return;
        }

        $this->applyTokensToQueryColumn($this, $column, $tokens);
    }

    /**
     * @param  list<string>  $tokens
     */
    private function applyTokensToQueryColumn(\Illuminate\Contracts\Database\Query\Builder $query, string $column, array $tokens): void
    {
        foreach ($tokens as $token) {
            $query->where($column, 'LIKE', "%{$token}%");
        }
    }

    /**
     * Split a search term into non-empty words.
     *
     * @return list<string>
     */
    private function searchTokens(?string $term): array
    {
        if ($term === null) {
            return [];
        }

        $trimmed = trim($term);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split('/\s+/u', $trimmed);
        if ($parts === false) {
            return [];
        }

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Filter processes linked to a specific organization (non-deleted pivot).
     */
    private function applyOrganizationIdFilter(?string $organizationId): void
    {
        if ($organizationId === null || trim($organizationId) === '') {
            return;
        }

        $this->whereOrganization(trim($organizationId));
    }

    /**
     * Apply created_at filter (exact date or date range).
     * Uses the same date the list shows: the earliest non-deleted organization registration.
     */
    private function applyCreatedAtFilter(?string $createdAt, ?string $createdAtFrom, ?string $createdAtTo): void
    {
        if ($createdAt) {
            $day = Date::parse($createdAt)->toDateString();
            $this->whereEarliestOrganizationRegistrationBetween($day, $day);

            return;
        }

        $this->applyOrganizationProcessDateRangeFilter($createdAtFrom, $createdAtTo);
    }

    /**
     * Apply process_date filter (exact date or date range).
     */
    private function applyProcessDateFilter(?string $processDate, ?string $processDateFrom, ?string $processDateTo): void
    {
        if ($processDate) {
            $this->whereDate('process_date', Date::parse($processDate)->format('Y-m-d'));

            return;
        }

        $this->applyDateRangeFilter('process_date', $processDateFrom, $processDateTo, false);
    }

    /**
     * Apply last_activity_date filter (date range only). Uses query params last_api_update_from / last_api_update_to.
     */
    private function applyLastApiUpdateFilter(?string $lastApiUpdateFrom, ?string $lastApiUpdateTo): void
    {
        $this->applyDateRangeFilter('last_activity_date', $lastApiUpdateFrom, $lastApiUpdateTo, false);
    }

    /**
     * Apply status filter: subscription (pivote) or judicial state on `processes.status` when requested.
     */
    private function applyStatusFilter(?string $status, bool $statusOnProcessTable = false, ?string $organizationId = null): void
    {
        if (! $status) {
            return;
        }

        $statusEnum = OrganizationProcessStatus::tryFrom($status);
        if (! $statusEnum) {
            return;
        }

        if ($statusOnProcessTable) {
            if ($statusEnum === OrganizationProcessStatus::ACTIVE) {
                $this->whereJudiciallyActive();
            } elseif ($statusEnum === OrganizationProcessStatus::INACTIVE) {
                $this->whereJudiciallyInactive();
            }

            return;
        }

        $scopedOrgId = $organizationId !== null && trim($organizationId) !== ''
            ? trim($organizationId)
            : null;

        $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($statusEnum, $scopedOrgId): void {
            if ($scopedOrgId !== null) {
                $query->where('organizations.id', $scopedOrgId);
            }

            if ($statusEnum === OrganizationProcessStatus::INACTIVE) {
                $query->where(function (\Illuminate\Contracts\Database\Query\Builder $statusQuery): void {
                    $statusQuery->where('organization_processes.status', OrganizationProcessStatus::INACTIVE->value)
                        ->orWhere('organization_processes.is_active', false);
                });
            } elseif ($statusEnum === OrganizationProcessStatus::ACTIVE) {
                $query->where('organization_processes.status', OrganizationProcessStatus::ACTIVE->value)
                    ->where('organization_processes.is_active', true);
            } else {
                $query->where('organization_processes.status', $statusEnum->value);
            }
        });
    }

    /**
     * Apply lawyer role filter.
     */
    private function applyRoleFilter(?string $role): void
    {
        if (! $role) {
            return;
        }

        $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($role): void {
            $query->where('organization_processes.lawyer_role', $role);
        });
    }

    /**
     * Apply severity color (semaphore) filter.
     */
    private function applySeverityColorFilter(?string $color): void
    {
        if (! $color) {
            return;
        }

        $this->whereHas('organizations', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($color): void {
            \Src\Application\Shared\Helpers\ProcessSeverityColorFilter::apply($query, $color);
        });
    }

    /**
     * Apply has_multiple_instances filter.
     */
    private function applyHasMultipleInstancesFilter(mixed $hasMultipleInstances): void
    {
        if ($hasMultipleInstances === null || $hasMultipleInstances === '') {
            return;
        }

        $hasMultiple = filter_var($hasMultipleInstances, FILTER_VALIDATE_BOOLEAN);

        $this->where('has_multiple_instances', $hasMultiple);
    }

    /**
     * Restrict to private (`is_private` true) or non-private processes.
     */
    private function applyPrivacyFilter(?string $privacy): void
    {
        if ($privacy === null || $privacy === '') {
            return;
        }

        if ($privacy === 'private') {
            $this->where('is_private', true);

            return;
        }

        if ($privacy === 'public') {
            $this->where('is_private', false);
        }
    }

    /**
     * Processes added through a completed alta-manual request (not Excel-only imports).
     */
    private function applyAltaManualFilter(mixed $altaManual): void
    {
        if ($altaManual === null || $altaManual === '') {
            return;
        }

        if (! filter_var($altaManual, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $this->whereExists(function (\Illuminate\Database\Query\Builder $query): void {
            $query->selectRaw('1')
                ->from('manual_registration_requests')
                ->whereColumn('manual_registration_requests.process_number', 'processes.process_number')
                ->where('manual_registration_requests.status', ManualRegistrationRequestStatus::Registered->value)
                ->whereExists(function (\Illuminate\Database\Query\Builder $pivot): void {
                    $pivot->selectRaw('1')
                        ->from('organization_processes')
                        ->whereColumn('organization_processes.process_id', 'processes.id')
                        ->whereColumn('organization_processes.organization_id', 'manual_registration_requests.organization_id')
                        ->whereNull('organization_processes.deleted_at');
                });
        });
    }

    /**
     * Processes with (or without) actuaciones marked as withdrawn on Rama Judicial.
     */
    private function applyRemovedFromJudicialBranchFilter(mixed $removed): void
    {
        if ($removed === null || $removed === '') {
            return;
        }

        $flag = filter_var($removed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($flag === null) {
            return;
        }

        $exists = function (\Illuminate\Database\Query\Builder $query): void {
            $query->selectRaw('1')
                ->from('process_actions')
                ->whereColumn('process_actions.process_id', 'processes.id')
                ->whereNotNull('process_actions.removed_from_judicial_branch_at');
        };

        if ($flag) {
            $this->whereExists($exists);

            return;
        }

        $this->whereNotExists($exists);
    }

    /**
     * Apply date range filter helper.
     *
     * @param  string  $column  The column name to filter.
     * @param  string|null  $from  Start date.
     * @param  string|null  $to  End date.
     * @param  bool  $useTime  Whether to use startOfDay/endOfDay or just date.
     */
    private function applyDateRangeFilter(string $column, ?string $from, ?string $to, bool $useTime = false): void
    {
        if (! $from && ! $to) {
            return;
        }

        if ($from && $to) {
            if ($useTime) {
                $this->whereBetween($column, [
                    Date::parse($from)->startOfDay(),
                    Date::parse($to)->endOfDay(),
                ]);
            } else {
                $this->whereBetween($column, [
                    Date::parse($from)->format('Y-m-d'),
                    Date::parse($to)->format('Y-m-d'),
                ]);
            }

            return;
        }

        if ($from) {
            if ($useTime) {
                $this->where($column, '>=', Date::parse($from)->startOfDay());
            } else {
                $this->whereDate($column, '>=', Date::parse($from)->format('Y-m-d'));
            }

            return;
        }

        // $to is set (we already checked !$from && !$to at the beginning)
        if ($useTime) {
            $this->where($column, '<=', Date::parse($to)->endOfDay());
        } else {
            $this->whereDate($column, '<=', Date::parse($to)->format('Y-m-d'));
        }
    }

    /**
     * Apply the date range filter for the organization_processes pivot table.
     * Matches the earliest registration date shown in the process list, not a later re-attachment.
     *
     * @param  string|null  $from  Start date.
     * @param  string|null  $to  End date.
     */
    private function applyOrganizationProcessDateRangeFilter(?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        $this->whereEarliestOrganizationRegistrationBetween(
            $from !== '' && $from !== '0' ? Date::parse($from)->toDateString() : null,
            $to !== '' && $to !== '0' ? Date::parse($to)->toDateString() : null,
        );
    }

    /**
     * Keep processes whose first organization registration falls in the range.
     * A later attachment (another org) must not pull in a radicado whose visible date is older.
     */
    private function whereEarliestOrganizationRegistrationBetween(?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        $start = $from ? Date::parse($from)->startOfDay() : null;
        $end = $to ? Date::parse($to)->endOfDay() : null;

        $this->whereExists(function (\Illuminate\Database\Query\Builder $query) use ($start, $end): void {
            $query->selectRaw('1')
                ->from('organization_processes as op_match')
                ->whereColumn('op_match.process_id', 'processes.id')
                ->whereNull('op_match.deleted_at')
                ->whereRaw('op_match.created_at = (
                    SELECT MIN(op_min.created_at)
                    FROM organization_processes AS op_min
                    WHERE op_min.process_id = op_match.process_id
                      AND op_min.deleted_at IS NULL
                )');

            if ($start && $end) {
                $query->whereBetween('op_match.created_at', [$start, $end]);
            } elseif ($start) {
                $query->where('op_match.created_at', '>=', $start);
            } elseif ($end) {
                $query->where('op_match.created_at', '<=', $end);
            }
        });
    }
}
