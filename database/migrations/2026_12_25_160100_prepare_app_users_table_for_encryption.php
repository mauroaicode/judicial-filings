<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_users', function (Blueprint $table): void {
            $table->dropUnique('app_users_email_unique');
            $table->dropUnique('app_users_identification_unique');
        });

        Schema::table('app_users', function (Blueprint $table): void {
            $table->text('email')->change();
            $table->text('identification')->change();
            $table->text('google_2fa_secret')->nullable()->change();
            $table->char('email_hash', 64)->nullable()->after('email')->unique('app_users_email_hash_unique');
            $table->char('identification_hash', 64)->nullable()->after('identification')->unique('app_users_identification_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('app_users', function (Blueprint $table): void {
            $table->dropUnique('app_users_email_hash_unique');
            $table->dropUnique('app_users_identification_hash_unique');
            $table->dropColumn(['email_hash', 'identification_hash']);
            $table->string('email', 255)->change();
            $table->string('identification', 255)->change();
            $table->string('google_2fa_secret', 255)->nullable()->change();
            $table->unique('email', 'app_users_email_unique');
            $table->unique('identification', 'app_users_identification_unique');
        });
    }
};
