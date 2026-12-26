<?php

declare(strict_types=1);

namespace Src\Domain\Process\QueryBuilders;

use Illuminate\Support\Facades\DB;
use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * @extends BaseQueryBuilder<\Src\Domain\Process\Models\ProcessSubject>
 */
class ProcessSubjectQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filter subjects attached to the given process (via pivot).
     *
     * @return $this
     */
    public function whereProcess(string $processId): self
    {
        return $this->whereHas('processes', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($processId): void {
            $query->where('processes.id', $processId);
        });
    }

    /**
     * Filter subjects by subject registration ID.
     *
     * @return $this
     */
    public function whereSubjectRegistrationId(int $subjectRegistrationId): self
    {
        return $this->where('subject_registration_id', $subjectRegistrationId);
    }

    /**
     * Verifica si ya existe un sujeto con el subject_registration_id dado (en toda la tabla).
     */
    public function existsBySubjectRegistrationId(int $subjectRegistrationId): bool
    {
        return $this->where('subject_registration_id', $subjectRegistrationId)->exists();
    }

    /**
     * Verifica si el proceso ya tiene asociado un sujeto con ese subject_registration_id (via pivot).
     */
    public function existsByProcessAndSubjectRegistrationId(string $processId, int $subjectRegistrationId): bool
    {
        return $this->where('subject_registration_id', $subjectRegistrationId)
            ->whereHas('processes', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($processId): void {
                $query->where('processes.id', $processId);
            })
            ->exists();
    }

    /**
     * Filter subjects by process (via pivot) and subject registration ID.
     *
     * @return $this
     */
    public function whereProcessAndRegistrationId(string $processId, int $subjectRegistrationId): self
    {
        return $this->where('subject_registration_id', $subjectRegistrationId)
            ->whereHas('processes', function (\Illuminate\Contracts\Database\Query\Builder $query) use ($processId): void {
                $query->where('processes.id', $processId);
            });
    }

    /**
     * Filter subjects by subject type.
     *
     * @return $this
     */
    public function whereSubjectType(string $subjectType): self
    {
        return $this->where('subject_type', $subjectType);
    }

    /**
     * Filter subjects that are cited.
     *
     * @return $this
     */
    public function whereCited(): self
    {
        return $this->where('is_cited', true);
    }

    /**
     * Order subjects by subject type.
     *
     * @return $this
     *
     * @phpstan-return static
     */
    public function orderedBySubjectType(): self
    {
        $this->orderBy('subject_type');

        return $this;
    }

    /**
     * Filter subjects by identification using the HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withIdentification(string $identification): self
    {
        return $this->where('identification_hash', BlindIndex::document($identification));
    }

    /**
     * Filter subjects matching every normalized word token via `process_subject_search_tokens`.
     *
     * @return $this
     */
    public function withNameTokens(string $term): self
    {
        $tokenHashes = BlindIndex::searchTokens($term);

        if ($tokenHashes === []) {
            $this->whereRaw('1 = 0');

            return $this;
        }

        foreach ($tokenHashes as $tokenHash) {
            $this->whereExists(function ($query) use ($tokenHash): void {
                $query->select(DB::raw(1))
                    ->from('process_subject_search_tokens')
                    ->whereColumn('process_subject_search_tokens.process_subject_id', 'process_subjects.id')
                    ->where('process_subject_search_tokens.token_hash', $tokenHash);
            });
        }

        return $this;
    }

    /**
     * Order subjects by priority (Demandante, Demandado, others).
     *
     * @return $this
     *
     * @phpstan-return static
     */
    public function orderedByPriority(): self
    {
        $this->orderByRaw(
            "CASE 
                WHEN UPPER(subject_type) LIKE '%DEMANDANTE%' THEN 1 
                WHEN UPPER(subject_type) LIKE '%DEMANDADO%' THEN 2 
                ELSE 3 
             END ASC"
        )->oldest();

        return $this;
    }
}
