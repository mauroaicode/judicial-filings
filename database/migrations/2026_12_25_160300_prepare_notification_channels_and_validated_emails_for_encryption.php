<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_notification_channels', function (Blueprint $table): void {
            $table->text('channel_value')->change();
            $table->char('channel_value_hash', 64)->nullable()->after('channel_value');
            $table->index(
                ['organization_id', 'channel_type', 'channel_value_hash'],
                'org_notif_channels_org_type_value_hash_idx'
            );
        });

        Schema::table('validated_notification_emails', function (Blueprint $table): void {
            $table->dropUnique('validated_notification_emails_email_unique');
        });

        Schema::table('validated_notification_emails', function (Blueprint $table): void {
            $table->text('email')->change();
            $table->char('email_hash', 64)->nullable()->after('email')->unique('validated_notification_emails_email_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('validated_notification_emails', function (Blueprint $table): void {
            $table->dropUnique('validated_notification_emails_email_hash_unique');
            $table->dropColumn('email_hash');
            $table->string('email', 255)->change();
            $table->unique('email', 'validated_notification_emails_email_unique');
        });

        Schema::table('organization_notification_channels', function (Blueprint $table): void {
            $table->dropIndex('org_notif_channels_org_type_value_hash_idx');
            $table->dropColumn('channel_value_hash');
            $table->string('channel_value', 255)->change();
        });
    }
};
