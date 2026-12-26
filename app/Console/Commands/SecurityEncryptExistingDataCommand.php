<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Src\Domain\Process\Support\ProcessSubjectSearchTokenIndexer;
use Src\Domain\Shared\Enums\BlindIndexType;
use Src\Domain\Shared\Support\BlindIndex;
use Src\Domain\Shared\Support\EncryptedColumnsRegistry;
use Src\Domain\Shared\Support\EncryptedPayloadDetector;

/**
 * Idempotently encrypts existing plaintext PII columns, computes missing blind-index hashes,
 * and populates `process_subject_search_tokens` for encrypted party names.
 */
class SecurityEncryptExistingDataCommand extends Command
{
    protected $signature = 'security:encrypt-existing-data
        {--table= : Restrict backfill to a single table name}
        {--dry-run : Inspect plaintext rows without writing to the database}
        {--chunk=500 : Number of rows processed per batch}';

    protected $description = 'Encrypt existing plaintext PII columns and build blind indexes / search tokens idempotently';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(50, (int) $this->option('chunk'));

        if ($dryRun) {
            $this->warn('Running in DRY-RUN mode. No database changes will be written.');
        }

        // Validate BLIND_INDEX_KEY before modifying anything.
        BlindIndex::email('preflight@check.local');

        $onlyTable = $this->option('table');

        foreach (EncryptedColumnsRegistry::definitions() as $definition) {
            if (is_string($onlyTable) && $onlyTable !== '' && $definition['table'] !== $onlyTable) {
                continue;
            }

            $this->processTable($definition, $chunkSize, $dryRun);
        }

        $this->info($dryRun ? 'Dry-run completed successfully.' : 'Encryption & blind-index backfill completed successfully.');

        return self::SUCCESS;
    }

    /**
     * @param  array{
     *     table: string,
     *     model: class-string,
     *     columns: array<string, BlindIndexType|null>,
     *     token_index_column?: string
     * }  $definition
     */
    private function processTable(array $definition, int $chunkSize, bool $dryRun): void
    {
        $table = $definition['table'];
        $columns = $definition['columns'];
        $tokenColumn = $definition['token_index_column'] ?? null;

        $selectColumns = ['id'];
        foreach ($columns as $column => $blindType) {
            $selectColumns[] = $column;
            if ($blindType !== null) {
                $selectColumns[] = $column.'_hash';
            }
        }

        $totalRows = DB::table($table)->count();
        $updatedRows = 0;
        $encryptedFields = 0;
        $hashedFields = 0;
        $tokenIndexedRows = 0;

        $this->line(sprintf('Processing <comment>%s</comment> (%d rows)...', $table, $totalRows));

        DB::table($table)
            ->select($selectColumns)
            ->orderBy('id')
            ->chunkById($chunkSize, function ($rows) use (
                $table,
                $columns,
                $tokenColumn,
                $dryRun,
                &$updatedRows,
                &$encryptedFields,
                &$hashedFields,
                &$tokenIndexedRows
            ): void {
                $subjectTokensBatch = [];

                foreach ($rows as $row) {
                    $updates = [];

                    foreach ($columns as $column => $blindType) {
                        $rawValue = $row->{$column};

                        if ($rawValue === null || $rawValue === '') {
                            if ($blindType !== null && $row->{$column.'_hash'} !== null) {
                                $updates[$column.'_hash'] = null;
                                $hashedFields++;
                            }

                            continue;
                        }

                        $rawString = (string) $rawValue;
                        $alreadyEncrypted = EncryptedPayloadDetector::isEncrypted($rawString);
                        $plaintext = $alreadyEncrypted ? Crypt::decryptString($rawString) : $rawString;

                        if (! $alreadyEncrypted) {
                            $updates[$column] = Crypt::encryptString($plaintext);
                            $encryptedFields++;
                        }

                        if ($blindType !== null) {
                            $expectedHash = BlindIndex::make($blindType, $plaintext);
                            if ($row->{$column.'_hash'} !== $expectedHash) {
                                $updates[$column.'_hash'] = $expectedHash;
                                $hashedFields++;
                            }
                        }

                        if ($tokenColumn === $column) {
                            $subjectTokensBatch[(string) $row->id] = $plaintext;
                        }
                    }

                    if ($updates !== []) {
                        $updatedRows++;
                        if (! $dryRun) {
                            DB::table($table)->where('id', $row->id)->update($updates);
                        }
                    }
                }

                if ($subjectTokensBatch !== []) {
                    $tokenIndexedRows += count($subjectTokensBatch);
                    if (! $dryRun) {
                        ProcessSubjectSearchTokenIndexer::syncBatch($subjectTokensBatch);
                    }
                }
            }, 'id');

        $this->info(sprintf(
            '  ✓ %-38s rows_updated=%d encrypted_fields=%d hashes=%d token_indexed=%d',
            $table,
            $updatedRows,
            $encryptedFields,
            $hashedFields,
            $tokenIndexedRows,
        ));
    }
}
