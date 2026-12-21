<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9B: one row per backup file kept on the server, and its progress.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Kept when the connection is deleted: the backup stays with its creator.
            $table->foreignId('connection_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('connection_name');
            $table->foreignId('created_by')->constrained('users');
            // A schedule is created in the next migration; the key is added there.
            $table->unsignedBigInteger('schedule_id')->nullable()->index();
            $table->string('engine', 32);
            $table->string('server_version', 128)->nullable();
            $table->string('database');
            $table->json('tables')->nullable();
            // Whole-database data-only backups: the tables they hold, emptied before a restore over the original.
            $table->json('covered_tables')->nullable();
            $table->string('content', 16);
            $table->string('kind', 16);
            $table->string('status', 16)->index();
            $table->string('phase', 32)->nullable();
            $table->string('current_object')->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->string('file_path')->nullable();
            $table->string('tool', 32)->nullable();
            $table->string('tool_version', 64)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamps();
            $table->index(['connection_profile_id', 'database']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backups');
    }
};
