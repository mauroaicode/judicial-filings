<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_registration_requests', function (Blueprint $table): void {
            $table->longText('plaintiffs')->nullable()->change();
            $table->longText('defendants')->nullable()->change();
            $table->longText('other_subjects')->nullable()->change();
        });

        Schema::table('app_user_daily_activities', function (Blueprint $table): void {
            $table->text('ip_address')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('app_user_daily_activities', function (Blueprint $table): void {
            $table->string('ip_address', 45)->nullable()->change();
        });

        Schema::table('manual_registration_requests', function (Blueprint $table): void {
            $table->json('plaintiffs')->nullable()->change();
            $table->json('defendants')->nullable()->change();
            $table->json('other_subjects')->nullable()->change();
        });
    }
};
