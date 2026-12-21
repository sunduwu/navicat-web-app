<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9B: one row per restore of a backup, and its progress.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_restores', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('backup_id')->constrained('database_backups')->cascadeOnDelete();
            $table->foreignId('target_connection_id')->nullable()->constrained('connection_profiles')->nullOnDelete();
            $table->string('target_connection_name');
            $table->string('target_database');
            $table->string('mode', 16);
            $table->boolean('keep_owners')->default(true);
            $table->foreignUuid('safety_backup_id')->nullable()->constrained('database_backups')->nullOnDelete();
            $table->string('status', 32)->index();
            $table->string('phase', 32)->nullable();
            $table->string('current_object')->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->json('warnings')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_restores');
    }
};
