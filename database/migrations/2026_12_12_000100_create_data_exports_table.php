<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Background exports (Phase 7A), one row per export. source and options are encrypted:
 * they may hold SQL and filter values, and are cleared when the export ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Kept when the connection is deleted, with the name it had then.
            $table->foreignId('connection_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('connection_name', 100);
            $table->string('name', 255);
            $table->string('format', 8);
            $table->string('source_kind', 8);
            $table->longText('source')->nullable();
            $table->longText('options')->nullable();

            $table->string('status', 16);
            $table->boolean('cancel_requested')->default(false);
            $table->string('session_id', 100)->nullable(); // the server session, to interrupt it
            $table->unsignedInteger('tables_total')->default(1);
            $table->unsignedInteger('tables_done')->default(0);
            $table->unsignedBigInteger('rows_written')->default(0);
            $table->unsignedBigInteger('rows_estimate')->nullable();
            $table->unsignedBigInteger('bytes_written')->default(0);
            $table->json('warnings')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->string('file_path', 255)->nullable(); // relative to the exports disk

            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'heartbeat_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_exports');
    }
};
