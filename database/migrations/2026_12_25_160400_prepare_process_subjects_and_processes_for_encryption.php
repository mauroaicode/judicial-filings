<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_subjects', function (Blueprint $table): void {
            $table->text('identification')->nullable()->change();
            $table->char('identification_hash', 64)->nullable()->after('identification')->index('process_subjects_identification_hash_index');
        });

        Schema::table('processes', function (Blueprint $table): void {
            $table->longText('litigants')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('processes', function (Blueprint $table): void {
            $table->text('litigants')->nullable()->change();
        });

        Schema::table('process_subjects', function (Blueprint $table): void {
            $table->dropIndex('process_subjects_identification_hash_index');
            $table->dropColumn('identification_hash');
            $table->string('identification', 255)->nullable()->change();
        });
    }
};
