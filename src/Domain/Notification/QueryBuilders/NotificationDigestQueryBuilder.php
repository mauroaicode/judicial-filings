<?php

declare(strict_types=1);

namespace Src\Domain\Notification\QueryBuilders;

use Src\Application\AppUser\Notification\Data\NotificationDigestFilterData;
use Src\Domain\Notification\Models\NotificationDigest;
use Src\Domain\Process\Models\ProcessAction;
use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;

/**
 * @template TModel of NotificationDigest
 *
 * @extends BaseQueryBuilder<TModel>
 */
class NotificationDigestQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filter by organization ID.
     */
    public function whereOrganization(string $organizationId): self
    {
        return $this->where('organization_id', $organizationId);
    }

    /**
     * Apply all filters from the data object.
     */
    public function filters(NotificationDigestFilterData $filters): self
    {
        $this->applyCreatedAtFilter($filters->created_at_from, $filters->created_at_to);
        $this->applyActionCriteriaFilters($filters);

        return $this->latest();
    }

    /**
     * Filter by reporting/digest date (created_at).
     */
    public function applyCreatedAtFilter(?string $from, ?string $to): self
    {
        if ($from && $to) {
            return $this->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59']);
        }

        if ($from) {
            return $this->where('created_at', '>=', $from.' 00:00:00');
        }

        if ($to) {
            return $this->where('created_at', '<=', $to.' 23:59:59');
        }

        return $this;
    }

    /**
     * Filter based on criteria belonging to the actions included in the digest.
     */
    public function applyActionCriteriaFilters(NotificationDigestFilterData $filters): self
    {
        if (! $filters->process_number &&
            ! $filters->registration_date_from && ! $filters->registration_date_to &&
            ! $filters->action_date_from && ! $filters->action_date_to &&
            ! $filters->term_start_date_from && ! $filters->term_start_date_to &&
            ! $filters->term_end_date_from && ! $filters->term_end_date_to
        ) {
            return $this;
        }

        return $this->whereIn('id', function ($subQuery) use ($filters): void {
            $subQuery->select('notification_digest_id')
                ->from('organization_notifications')
                ->where('notifiable_type', (new ProcessAction)->getMorphClass())
                ->join('process_actions', 'process_actions.id', '=', 'organization_notifications.notifiable_id')
                ->join('processes', 'processes.id', '=', 'process_actions.process_id');

            if ($filters->process_number) {
                $subQuery->where('processes.process_number', 'LIKE', '%'.$filters->process_number.'%');
            }

            if ($filters->registration_date_from) {
                $subQuery->where('process_actions.registration_date', '>=', $filters->registration_date_from);
            }

            if ($filters->registration_date_to) {
                $subQuery->where('process_actions.registration_date', '<=', $filters->registration_date_to);
            }

            if ($filters->action_date_from) {
                $subQuery->where('process_actions.action_date', '>=', $filters->action_date_from);
            }

            if ($filters->action_date_to) {
                $subQuery->where('process_actions.action_date', '<=', $filters->action_date_to);
            }

            if ($filters->term_start_date_from) {
                $subQuery->whereNotNull('process_actions.start_date')
                    ->where('process_actions.start_date', '>=', $filters->term_start_date_from);
            }

            if ($filters->term_start_date_to) {
                $subQuery->whereNotNull('process_actions.start_date')
                    ->where('process_actions.start_date', '<=', $filters->term_start_date_to);
            }

            if ($filters->term_end_date_from) {
                $subQuery->whereNotNull('process_actions.end_date')
                    ->where('process_actions.end_date', '>=', $filters->term_end_date_from);
            }

            if ($filters->term_end_date_to) {
                $subQuery->whereNotNull('process_actions.end_date')
                    ->where('process_actions.end_date', '<=', $filters->term_end_date_to);
            }
        });
    }
}
