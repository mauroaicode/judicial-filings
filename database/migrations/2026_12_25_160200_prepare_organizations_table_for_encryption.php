<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->text('identification')->nullable()->change();
            $table->text('phone')->nullable()->change();
            $table->text('email')->nullable()->change();
            $table->text('contact_person')->nullable()->change();
            $table->char('identification_hash', 64)->nullable()->after('identification')->index('organizations_identification_hash_index');
            $table->char('phone_hash', 64)->nullable()->after('phone')->index('organizations_phone_hash_index');
            $table->char('email_hash', 64)->nullable()->after('email')->index('organizations_email_hash_index');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropIndex('organizations_identification_hash_index');
            $table->dropIndex('organizations_phone_hash_index');
            $table->dropIndex('organizations_email_hash_index');
            $table->dropColumn(['identification_hash', 'phone_hash', 'email_hash']);
            $table->string('identification', 255)->nullable()->change();
            $table->string('phone', 255)->nullable()->change();
            $table->string('email', 255)->nullable()->change();
            $table->string('contact_person', 255)->nullable()->change();
        });
    }
};
