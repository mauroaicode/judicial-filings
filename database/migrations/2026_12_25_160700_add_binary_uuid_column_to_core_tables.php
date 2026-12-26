<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Core domain tables receiving a public BINARY(16) `uuid` column compatible with MySQL UUID_TO_BIN().
     *
     * @var list<string>
     */
    private const TABLES = [
        'users',
        'app_users',
        'organizations',
        'processes',
        'process_actions',
        'process_subjects',
        'tasks',
        'keywords',
        'ai_chats',
        'ai_chat_messages',
        'notification_digests',
        'organization_notification_channels',
        'manual_registration_requests',
        'process_exports',
        'process_import_batches',
        'process_timeline_events',
        'court_directory_entries',
        'judicial_sync_runs',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'uuid')) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` ADD COLUMN `uuid` BINARY(16) NULL AFTER `id`");
            DB::statement("UPDATE `{$table}` SET `uuid` = UUID_TO_BIN(`id`) WHERE `uuid` IS NULL");
            DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN `uuid` BINARY(16) NOT NULL");
            DB::statement("ALTER TABLE `{$table}` ADD UNIQUE INDEX `{$table}_uuid_unique` (`uuid`)");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'uuid')) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$table}_uuid_unique`");
            DB::statement("ALTER TABLE `{$table}` DROP COLUMN `uuid`");
        }
    }
};
