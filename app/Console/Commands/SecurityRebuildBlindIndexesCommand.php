<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Src\Domain\Process\Support\ProcessSubjectSearchTokenIndexer;
use Src\Domain\Shared\Support\BlindIndex;
use Src\Domain\Shared\Support\EncryptedColumnsRegistry;
use Src\Domain\Shared\Support\EncryptedPayloadDetector;

/**
 * Recomputes all HMAC-SHA256 `*_hash` blind indexes and `process_subject_search_tokens`
 * using the current `BLIND_INDEX_KEY` (used after rotating BLIND_INDEX_KEY).
 */
class SecurityRebuildBlindIndexesCommand extends Command
{
    protected $signature = 'security:rebuild-blind-indexes
        {--dry-run : Count records without writing}
        {--chunk=500 : Number of rows processed per batch}';

    protected $description = 'Rebuild all HMAC-SHA256 blind indexes and search token hashes with the current BLIND_INDEX_KEY';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(50, (int) $this->option('chunk'));

        if ($dryRun) {
            $this->warn('Running in DRY-RUN mode. No database changes will be written.');
        }

        BlindIndex::email('preflight@check.local');

        foreach (EncryptedColumnsRegistry::definitions() as $definition) {
            $table = $definition['table'];
            $tokenColumn = $definition['token_index_column'] ?? null;
            $indexedColumns = array_filter($definition['columns'], static fn ($type): bool => $type !== null);

            if ($indexedColumns === [] && $tokenColumn === null) {
                continue;
            }

            $select = ['id'];
            foreach (array_keys($indexedColumns) as $col) {
                $select[] = $col;
            }
            if ($tokenColumn !== null && ! in_array($tokenColumn, $select, true)) {
                $select[] = $tokenColumn;
            }

            $rebuiltRows = 0;

            DB::table($table)
                ->select($select)
                ->orderBy('id')
                ->chunkById($chunkSize, function ($rows) use ($table, $indexedColumns, $tokenColumn, $dryRun, &$rebuiltRows): void {
                    $tokenBatch = [];

                    foreach ($rows as $row) {
                        $updates = [];

                        foreach ($indexedColumns as $column => $type) {
                            $raw = $row->{$column};

                            if ($raw === null || $raw === '') {
                                $updates[$column.'_hash'] = null;

                                continue;
                            }

                            $rawString = (string) $raw;
                            $plaintext = EncryptedPayloadDetector::isEncrypted($rawString)
                                ? Crypt::decryptString($rawString)
                                : $rawString;

                            $updates[$column.'_hash'] = BlindIndex::make($type, $plaintext);
                        }

                        if ($tokenColumn !== null) {
                            $rawTokenText = $row->{$tokenColumn};
                            if ($rawTokenText !== null && $rawTokenText !== '') {
                                $rawString = (string) $rawTokenText;
                                $tokenBatch[(string) $row->id] = EncryptedPayloadDetector::isEncrypted($rawString)
                                    ? Crypt::decryptString($rawString)
                                    : $rawString;
                            } else {
                                $tokenBatch[(string) $row->id] = null;
                            }
                        }

                        if ($updates !== []) {
                            $rebuiltRows++;
                            if (! $dryRun) {
                                DB::table($table)->where('id', $row->id)->update($updates);
                            }
                        }
                    }

                    if ($tokenBatch !== [] && ! $dryRun) {
                        ProcessSubjectSearchTokenIndexer::syncBatch($tokenBatch);
                    }
                }, 'id');

            $this->info(sprintf('  ✓ %-38s rebuilt_rows=%d', $table, $rebuiltRows));
        }

        return self::SUCCESS;
    }
}
