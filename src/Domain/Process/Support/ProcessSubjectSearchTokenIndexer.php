<?php

declare(strict_types=1);

namespace Src\Domain\Process\Support;

use Illuminate\Support\Facades\DB;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * Maintains HMAC-SHA256 token blind indexes for encrypted `process_subjects.name_or_business_name`
 * so word-based party search keeps working fast via MySQL B-Tree indexes without storing plaintext names.
 */
final class ProcessSubjectSearchTokenIndexer
{
    public static function sync(string $processSubjectId, ?string $nameOrBusinessName): void
    {
        $hashes = BlindIndex::searchTokens($nameOrBusinessName);

        DB::table('process_subject_search_tokens')
            ->where('process_subject_id', $processSubjectId)
            ->delete();

        if ($hashes === []) {
            return;
        }

        $rows = array_map(
            static fn (string $hash): array => [
                'process_subject_id' => $processSubjectId,
                'token_hash' => $hash,
            ],
            $hashes,
        );

        DB::table('process_subject_search_tokens')->insertOrIgnore($rows);
    }

    /**
     * Bulk-replaces search tokens for a batch of subject ID => plaintext name pairs.
     *
     * @param  array<string, string|null>  $subjectsById
     */
    public static function syncBatch(array $subjectsById): void
    {
        if ($subjectsById === []) {
            return;
        }

        $ids = array_keys($subjectsById);

        DB::table('process_subject_search_tokens')
            ->whereIn('process_subject_id', $ids)
            ->delete();

        $rows = [];

        foreach ($subjectsById as $subjectId => $name) {
            foreach (BlindIndex::searchTokens($name) as $hash) {
                $rows[] = [
                    'process_subject_id' => $subjectId,
                    'token_hash' => $hash,
                ];
            }
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('process_subject_search_tokens')->insertOrIgnore($chunk);
        }
    }
}
