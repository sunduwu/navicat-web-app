<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9B: backups made daily or weekly, with their retention.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_profile_id')->constrained()->cascadeOnDelete();
            $table->string('database');
            $table->json('tables')->nullable();
            $table->string('content', 16);
            $table->string('frequency', 16);
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->string('time', 5);
            $table->unsignedSmallInteger('keep_last')->nullable();
            $table->unsignedSmallInteger('keep_days')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_schedules');
    }
};
