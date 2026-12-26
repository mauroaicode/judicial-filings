<?php

declare(strict_types=1);

namespace Src\Domain\Process\QueryBuilders;

use Illuminate\Support\Facades\Date;
use Src\Application\Shared\Helpers\ProcessActionIdentityHelper;
use Src\Application\Shared\Process\Data\ProcessActionFilterData;
use Src\Domain\Process\Models\ProcessAction;
use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;

/**
 * @extends BaseQueryBuilder<ProcessAction>
 */
class ProcessActionQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filter actions by process ID.
     *
     * @return $this
     */
    public function whereProcess(string $processId): self
    {
        return $this->where('process_id', $processId);
    }

    /**
     * Filter actions by action registration ID.
     *
     * @return $this
     */
    public function whereActionRegistrationId(int $actionRegistrationId): self
    {
        return $this->where('action_registration_id', $actionRegistrationId);
    }

    /**
     * Verifica si ya existe una actuación con el action_registration_id dado para un proceso específico.
     */
    public function existsByActionRegistrationId(string $processId, int $actionRegistrationId): bool
    {
        return $this->whereProcess($processId)
            ->whereActionRegistrationId($actionRegistrationId)
            ->exists();
    }

    /**
     * Same actuación content already stored on another instance of the radicado.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function existsDuplicateForRadicado(string $processNumber, array $attributes): bool
    {
        $targetFingerprint = ProcessActionIdentityHelper::fingerprintFromAttributes($attributes);

        foreach (ProcessAction::query()
            ->whereHas('process', fn (\Illuminate\Contracts\Database\Query\Builder $query) => $query->where('process_number', $processNumber))
            ->cursor() as $action) {
            if (ProcessActionIdentityHelper::fingerprint($action) === $targetFingerprint) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match actuación identity (content) within a radicado, excluding Rama idRegActuacion.
     */
    public function whereMatchesContentIdentity(string $processNumber, ProcessAction $action): self
    {
        $ids = $this->matchingContentFingerprintIds(
            $processNumber,
            ProcessActionIdentityHelper::fingerprint($action),
        );

        if ($ids->isEmpty()) {
            return $this->whereRaw('0 = 1');
        }

        return $this->whereIn('id', $ids->all());
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function matchingContentFingerprintIds(string $processNumber, string $targetFingerprint): \Illuminate\Support\Collection
    {
        return ProcessAction::query()
            ->whereHas('process', fn (\Illuminate\Contracts\Database\Query\Builder $query) => $query->where('process_number', $processNumber))
            ->get(['id', 'action_date', 'action', 'annotation', 'registration_date'])
            ->filter(fn (ProcessAction $action): bool => ProcessActionIdentityHelper::fingerprint($action) === $targetFingerprint)
            ->pluck('id');
    }

    /**
     * Filter actions by process and action registration ID.
     *
     * @return $this
     */
    public function whereProcessAndRegistrationId(string $processId, int $actionRegistrationId): self
    {
        return $this->whereProcess($processId)
            ->whereActionRegistrationId($actionRegistrationId);
    }

    /**
     * Order actions by action date (most recent first).
     *
     * @return $this
     */
    public function orderedByActionDate(): self
    {
        return $this->latest('action_date');
    }

    /**
     * Order actions by registration date (most recent first).
     *
     * @return $this
     */
    public function orderedByRegistrationDate(): self
    {
        return $this->latest('registration_date');
    }

    /**
     * Order actions by cons_action descending (mayor a menor).
     */
    public function orderedByConsActionDesc(): static
    {
        $this->orderByDesc('cons_action');

        return $this;
    }

    /**
     * Apply filters to the process action query.
     *
     * @param  ProcessActionFilterData  $data  The filtering criteria.
     * @return $this
     */
    public function filters(ProcessActionFilterData $data): self
    {
        $this->applyActionDateFilter($data->action_date_from, $data->action_date_to);
        $this->applyRegistrationDateFilter($data->registration_date_from, $data->registration_date_to);
        $this->applySearchFilter($data->search);
        $this->applyAlertSlugFilter($data->alert_slug);

        // Smart Filters
        $this->applyProcessNumberFilter($data->process_number);
        $this->applyActionDateFilter($data->date_from, $data->date_to);
        $this->applyAlertLevelFilter($data->alert_level);
        $this->applyLawyerRoleFilter($data->lawyer_role);
        $this->applyRemovedFromJudicialBranchFilter($data->removed_from_judicial_branch);

        return $this;
    }

    /**
     * Apply action date filter (date range).
     */
    private function applyActionDateFilter(?string $from, ?string $to): void
    {
        $this->applyDateRangeFilter('action_date', $from, $to);
    }

    /**
     * Apply registration date filter (date range).
     */
    private function applyRegistrationDateFilter(?string $from, ?string $to): void
    {
        $this->applyDateRangeFilter('registration_date', $from, $to);
    }

    /**
     * Apply search filter (searches in action and annotation fields).
     */
    private function applySearchFilter(?string $search): void
    {
        if (! $search) {
            return;
        }

        $this->where(function (\Illuminate\Contracts\Database\Query\Builder $query) use ($search): void {
            $query->where('action', 'LIKE', "%{$search}%")
                ->orWhere('annotation', 'LIKE', "%{$search}%");
        });
    }

    /**
     * Filter actions that have the given alert keyword (by slug) via process_action_alert_action_keyword.
     */
    private function applyAlertSlugFilter(?string $alertSlug): void
    {
        if (! $alertSlug || trim($alertSlug) === '') {
            return;
        }

        $this->whereHas('alertActionKeywords', function (\Illuminate\Contracts\Database\Query\Builder $q) use ($alertSlug): void {
            $q->where('slug', trim($alertSlug));
        });
    }

    /**
     * Filter by process number.
     */
    private function applyProcessNumberFilter(?string $processNumber): void
    {
        if (! $processNumber) {
            return;
        }

        $this->whereHas('process', function (\Illuminate\Contracts\Database\Query\Builder $q) use ($processNumber): void {
            $q->where('process_number', 'LIKE', "%{$processNumber}%");
        });
    }

    /**
     * Filter by inactivity alert level in the organization_processes pivot.
     */
    private function applyAlertLevelFilter(?string $level): void
    {
        if (! $level) {
            return;
        }

        $this->whereHas('process.organizations', function (\Illuminate\Contracts\Database\Query\Builder $q) use ($level): void {
            $q->where('organization_processes.inactivity_alert_level', $level);
        });
    }

    /**
     * Filter by lawyer role in the organization_processes pivot.
     */
    private function applyLawyerRoleFilter(?string $role): void
    {
        if (! $role) {
            return;
        }

        $this->whereHas('process.organizations', function (\Illuminate\Contracts\Database\Query\Builder $q) use ($role): void {
            $q->where('organization_processes.lawyer_role', $role);
        });
    }

    /**
     * Filter by admin mark “retirada en Rama Judicial”.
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

        if ($flag) {
            $this->whereNotNull('removed_from_judicial_branch_at');

            return;
        }

        $this->whereNull('removed_from_judicial_branch_at');
    }

    /**
     * Apply date range filter helper.
     *
     * @param  string  $column  The column name to filter.
     * @param  string|null  $from  Start date.
     * @param  string|null  $to  End date.
     */
    private function applyDateRangeFilter(string $column, ?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        if ($from && $to) {
            $this->whereBetween($column, [
                Date::parse($from)->startOfDay(),
                Date::parse($to)->endOfDay(),
            ]);

            return;
        }

        if ($from) {
            $this->where($column, '>=', Date::parse($from)->startOfDay());

            return;
        }

        // $to is set (we already checked !$from && !$to at the beginning)
        $this->where($column, '<=', Date::parse($to)->endOfDay());
    }
}
