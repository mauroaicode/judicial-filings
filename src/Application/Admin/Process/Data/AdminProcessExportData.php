<?php

declare(strict_types=1);

namespace Src\Application\Admin\Process\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Data;
use Src\Application\Shared\Data\ProcessFilterData;
use Src\Application\Shared\Traits\TranslatableDataAttributesTrait;
use Src\Domain\OrganizationProcess\Enums\OrganizationProcessStatus;

class AdminProcessExportData extends Data
{
    use TranslatableDataAttributesTrait;

    public function __construct(
        public ?string $process_number = null,
        public ?string $court = null,
        public ?string $process_class = null,
        public ?string $plaintiff = null,
        public ?string $defendant = null,
        public ?string $other_subjects = null,
        public ?string $organization = null,
        public ?string $organization_id = null,
        #[Date]
        public ?string $created_at = null,
        #[Date]
        public ?string $created_at_from = null,
        #[Date]
        public ?string $created_at_to = null,
        #[Date]
        public ?string $process_date = null,
        #[Date]
        public ?string $process_date_from = null,
        #[Date]
        public ?string $process_date_to = null,
        #[Date]
        public ?string $last_api_update_from = null,
        #[Date]
        public ?string $last_api_update_to = null,
        #[In([
            OrganizationProcessStatus::ACTIVE->value,
            OrganizationProcessStatus::INACTIVE->value,
            OrganizationProcessStatus::PENDING_HEARING->value,
            OrganizationProcessStatus::SUSPENDED_INSOLVENCY->value,
            OrganizationProcessStatus::SUSPENDED_PAYMENT_AGREEMENT->value,
            OrganizationProcessStatus::SUSPENDED->value,
        ])]
        public ?string $status = null,
        public mixed $has_multiple_instances = null,
        #[In(['plaintiff', 'defendant', 'none'])]
        public ?string $lawyer_role = null,
        #[In([
            'red',
            'yellow',
            'green',
            'none',
            OrganizationProcessStatus::PENDING_HEARING->value,
            OrganizationProcessStatus::SUSPENDED_INSOLVENCY->value,
            OrganizationProcessStatus::SUSPENDED_PAYMENT_AGREEMENT->value,
            OrganizationProcessStatus::SUSPENDED->value,
        ])]
        public ?string $severity_color = null,
        #[In(['private', 'public'])]
        public ?string $privacy = null,
        public mixed $alta_manual = null,
        public mixed $removed_from_judicial_branch = null,
        #[BooleanType]
        public bool $include_plaintiffs = true,
        #[BooleanType]
        public bool $include_defendants = true,
        #[BooleanType]
        public bool $include_other_subjects = true,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'organization_id' => ['nullable', 'uuid', 'exists:organizations,id'],
        ];
    }

    public function toProcessFilterData(): ProcessFilterData
    {
        return new ProcessFilterData(
            process_number: $this->process_number,
            court: $this->court,
            process_class: $this->process_class,
            plaintiff: $this->plaintiff,
            defendant: $this->defendant,
            other_subjects: $this->other_subjects,
            organization: $this->organization,
            organization_id: $this->organization_id,
            created_at: $this->created_at,
            created_at_from: $this->created_at_from,
            created_at_to: $this->created_at_to,
            process_date: $this->process_date,
            process_date_from: $this->process_date_from,
            process_date_to: $this->process_date_to,
            last_api_update_from: $this->last_api_update_from,
            last_api_update_to: $this->last_api_update_to,
            status: $this->status,
            status_on_process_table: false,
            has_multiple_instances: $this->has_multiple_instances,
            lawyer_role: $this->lawyer_role,
            severity_color: $this->severity_color,
            privacy: $this->privacy,
            alta_manual: $this->alta_manual,
            removed_from_judicial_branch: $this->removed_from_judicial_branch,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toFilterArray(): array
    {
        return [
            'scope' => 'admin_processes',
            'process_number' => $this->process_number,
            'court' => $this->court,
            'process_class' => $this->process_class,
            'plaintiff' => $this->plaintiff,
            'defendant' => $this->defendant,
            'other_subjects' => $this->other_subjects,
            'organization' => $this->organization,
            'organization_id' => $this->organization_id,
            'created_at' => $this->created_at,
            'created_at_from' => $this->created_at_from,
            'created_at_to' => $this->created_at_to,
            'process_date' => $this->process_date,
            'process_date_from' => $this->process_date_from,
            'process_date_to' => $this->process_date_to,
            'last_api_update_from' => $this->last_api_update_from,
            'last_api_update_to' => $this->last_api_update_to,
            'status' => $this->status,
            'has_multiple_instances' => $this->has_multiple_instances,
            'lawyer_role' => $this->lawyer_role,
            'severity_color' => $this->severity_color,
            'privacy' => $this->privacy,
            'alta_manual' => $this->alta_manual,
            'removed_from_judicial_branch' => $this->removed_from_judicial_branch,
            'include_plaintiffs' => $this->include_plaintiffs,
            'include_defendants' => $this->include_defendants,
            'include_other_subjects' => $this->include_other_subjects,
        ];
    }

    public function needsSubjects(): bool
    {
        return $this->include_plaintiffs || $this->include_defendants || $this->include_other_subjects;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function hydrate(array $filters): self
    {
        $str = static fn (string $key): ?string => isset($filters[$key]) && is_string($filters[$key]) && $filters[$key] !== ''
            ? $filters[$key]
            : null;

        return new self(
            process_number: $str('process_number'),
            court: $str('court'),
            process_class: $str('process_class'),
            plaintiff: $str('plaintiff'),
            defendant: $str('defendant'),
            other_subjects: $str('other_subjects'),
            organization: $str('organization'),
            organization_id: $str('organization_id'),
            created_at: $str('created_at'),
            created_at_from: $str('created_at_from'),
            created_at_to: $str('created_at_to'),
            process_date: $str('process_date'),
            process_date_from: $str('process_date_from'),
            process_date_to: $str('process_date_to'),
            last_api_update_from: $str('last_api_update_from'),
            last_api_update_to: $str('last_api_update_to'),
            status: $str('status'),
            has_multiple_instances: $filters['has_multiple_instances'] ?? null,
            lawyer_role: $str('lawyer_role'),
            severity_color: $str('severity_color'),
            privacy: $str('privacy'),
            alta_manual: $filters['alta_manual'] ?? null,
            removed_from_judicial_branch: $filters['removed_from_judicial_branch'] ?? null,
            include_plaintiffs: (bool) ($filters['include_plaintiffs'] ?? true),
            include_defendants: (bool) ($filters['include_defendants'] ?? true),
            include_other_subjects: (bool) ($filters['include_other_subjects'] ?? true),
        );
    }
}
