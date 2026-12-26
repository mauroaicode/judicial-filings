<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_email_unique');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->text('email')->change();
            $table->text('phone')->change();
            $table->text('address')->change();
            $table->text('google_2fa_secret')->nullable()->change();
            $table->char('email_hash', 64)->nullable()->after('email')->unique('users_email_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_email_hash_unique');
            $table->dropColumn('email_hash');
            $table->string('email', 255)->change();
            $table->string('phone', 255)->change();
            $table->string('address', 255)->change();
            $table->string('google_2fa_secret', 255)->nullable()->change();
            $table->unique('email', 'users_email_unique');
        });
    }
};
