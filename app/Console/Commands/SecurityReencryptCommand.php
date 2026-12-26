<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Src\Domain\Shared\Support\EncryptedColumnsRegistry;
use Src\Domain\Shared\Support\EncryptedPayloadDetector;

/**
 * Re-encrypts all encrypted PII columns using the current `APP_KEY` (supports `APP_PREVIOUS_KEYS` rotation).
 */
class SecurityReencryptCommand extends Command
{
    protected $signature = 'security:reencrypt
        {--dry-run : Count records that would be re-encrypted without writing}
        {--chunk=500 : Number of rows processed per batch}';

    protected $description = 'Re-encrypt all encrypted PII columns with the current APP_KEY (for key rotation with APP_PREVIOUS_KEYS)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(50, (int) $this->option('chunk'));

        if ($dryRun) {
            $this->warn('Running in DRY-RUN mode. No database changes will be written.');
        }

        foreach (EncryptedColumnsRegistry::definitions() as $definition) {
            $table = $definition['table'];
            $columnNames = array_keys($definition['columns']);
            $updatedRows = 0;

            DB::table($table)
                ->select(array_merge(['id'], $columnNames))
                ->orderBy('id')
                ->chunkById($chunkSize, function ($rows) use ($table, $columnNames, $dryRun, &$updatedRows): void {
                    foreach ($rows as $row) {
                        $updates = [];

                        foreach ($columnNames as $column) {
                            $raw = $row->{$column};

                            if ($raw === null || $raw === '') {
                                continue;
                            }

                            $rawString = (string) $raw;
                            $plaintext = EncryptedPayloadDetector::isEncrypted($rawString)
                                ? Crypt::decryptString($rawString)
                                : $rawString;

                            $updates[$column] = Crypt::encryptString($plaintext);
                        }

                        if ($updates !== []) {
                            $updatedRows++;
                            if (! $dryRun) {
                                DB::table($table)->where('id', $row->id)->update($updates);
                            }
                        }
                    }
                }, 'id');

            $this->info(sprintf('  ✓ %-38s reencrypted_rows=%d', $table, $updatedRows));
        }

        return self::SUCCESS;
    }
}
