<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('process_subject_search_tokens', function (Blueprint $table): void {
            $table->id();
            $table->char('process_subject_id', 36);
            $table->char('token_hash', 64);

            $table->foreign('process_subject_id')
                ->references('id')
                ->on('process_subjects')
                ->cascadeOnDelete();

            $table->unique(['process_subject_id', 'token_hash'], 'ps_search_tokens_subject_token_unique');
            $table->index(['token_hash', 'process_subject_id'], 'ps_search_tokens_token_subject_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_subject_search_tokens');
    }
};
