<?php

declare(strict_types=1);

namespace Src\Domain\Task\QueryBuilders;

use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Task\Enums\TaskStatus;
use Src\Domain\Task\Enums\TaskType;
use Src\Domain\Task\Models\Task;

/**
 * @extends BaseQueryBuilder<Task>
 */
class TaskQueryBuilder extends BaseQueryBuilder
{
    public function whereOrganization(string $organizationId): self
    {
        return $this->where('organization_id', $organizationId);
    }

    public function whereAdmin(bool $isAdmin = true): self
    {
        return $this->where('is_admin', $isAdmin);
    }

    public function whereAppUser(): self
    {
        return $this->where('is_admin', false);
    }

    public function whereProcess(string $processId): self
    {
        return $this->where('process_id', $processId);
    }

    public function whereType(TaskType|string $type): self
    {
        $value = $type instanceof TaskType ? $type->value : $type;

        return $this->where('type', $value);
    }

    /**
     * @param  list<TaskType|string>  $types
     */
    public function whereTypeIn(array $types): self
    {
        $values = array_map(
            static fn (TaskType|string $type): string => $type instanceof TaskType ? $type->value : $type,
            $types,
        );

        return $this->whereIn('type', $values);
    }

    public function wherePausesProcess(): self
    {
        return $this->whereTypeIn(TaskType::pausingValues());
    }

    public function whereStatus(TaskStatus|string $status): self
    {
        $value = $status instanceof TaskStatus ? $status->value : $status;

        return $this->where('status', $value);
    }

    public function excludingCompleted(): self
    {
        return $this->where('status', '!=', TaskStatus::COMPLETED->value);
    }

    public function orderedByCreatedAt(): self
    {
        return $this->latest();
    }
}
