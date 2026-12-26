<?php

declare(strict_types=1);

namespace Src\Domain\Organization\QueryBuilders;

use Illuminate\Support\Facades\Date;
use Src\Application\Admin\Organization\Data\OrganizationFilterData;
use Src\Domain\Organization\Enums\OrganizationType;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * @extends BaseQueryBuilder<Organization>
 */
class OrganizationQueryBuilder extends BaseQueryBuilder
{
    /**
     * Include relationships for listing.
     *
     * @return $this
     */
    public function withRelations(): self
    {
        return $this->with(['appUsers'])
            ->withExists(['notificationChannels as is_receiving_notifications' => function ($query): void {
                $query->whereIn('channel_type', ['email', 'whatsapp', 'sms', 'internal'])
                    ->where('is_active', true);
            }]);
    }

    /**
     * Order by created_at descending.
     *
     * @return $this
     */
    public function orderedByCreatedAt(): self
    {
        $this->latest();

        return $this;
    }

    /**
     * Organizations with `is_active` = true.
     *
     * @return $this
     */
    public function whereActive(): self
    {
        $this->where('is_active', true);

        return $this;
    }

    /**
     * Organizations with `is_active` = false.
     *
     * @return $this
     */
    public function whereInactive(): self
    {
        $this->where('is_active', false);

        return $this;
    }

    /**
     * Organizations eligible for process sync and actuación notifications.
     *
     * @return $this
     */
    public function whereCanTrackProcesses(): self
    {
        $this->where('is_active', true)
            ->where('is_process_tracking_enabled', true);

        return $this;
    }

    /**
     * Organizations with type `natural`.
     *
     * @return $this
     */
    public function whereNatural(): self
    {
        $this->where('type', OrganizationType::NATURAL->value);

        return $this;
    }

    /**
     * Organizations with type `juridical`.
     *
     * @return $this
     */
    public function whereJuridical(): self
    {
        $this->where('type', OrganizationType::JURIDICAL->value);

        return $this;
    }

    /**
     * Apply filters to the organization query.
     *
     * @return $this
     */
    public function filters(OrganizationFilterData $data): self
    {
        $this->applyNameFilter($data->name);
        $this->applyTypeFilter($data->type);
        $this->applyEmailFilter($data->email);
        $this->applyIsActiveFilter($data->is_active);
        $this->applyCreatedAtRangeFilter($data->created_at_from, $data->created_at_to);

        return $this;
    }

    private function applyNameFilter(?string $name): void
    {
        if ($name === null || $name === '') {
            return;
        }

        $this->where('name', 'LIKE', '%'.$name.'%');
    }

    private function applyTypeFilter(?string $type): void
    {
        if ($type === null || $type === '') {
            return;
        }

        $this->where('type', $type);
    }

    /**
     * Filters by exact email using the HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withEmail(string $email): self
    {
        return $this->where('email_hash', BlindIndex::email($email));
    }

    /**
     * Filters by exact identification using the HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withIdentification(string $identification): self
    {
        return $this->where('identification_hash', BlindIndex::document($identification));
    }

    /**
     * Filters by exact phone using the HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withPhone(string $phone): self
    {
        return $this->where('phone_hash', BlindIndex::phone($phone));
    }

    private function applyEmailFilter(?string $email): void
    {
        if ($email === null || $email === '') {
            return;
        }

        $this->withEmail($email);
    }

    private function applyIsActiveFilter(?string $isActive): void
    {
        if ($isActive === null || $isActive === '') {
            return;
        }

        $value = $isActive === 'active';

        $this->where('is_active', $value);
    }

    private function applyCreatedAtRangeFilter(?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        if ($from && $to) {
            $this->whereBetween('created_at', [
                Date::parse($from)->startOfDay(),
                Date::parse($to)->endOfDay(),
            ]);

            return;
        }

        if ($from) {
            $this->whereDate('created_at', '>=', Date::parse($from)->format('Y-m-d'));
        }

        if ($to) {
            $this->whereDate('created_at', '<=', Date::parse($to)->format('Y-m-d'));
        }
    }
}
