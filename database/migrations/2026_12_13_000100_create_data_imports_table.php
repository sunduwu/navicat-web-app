<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imports (Phase 7B), from the upload to the report. Columns that can hold the user's
 * data (target, options, inspection, bad_rows, error_message) are encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Kept when the connection is deleted, with the name it had then.
            $table->foreignId('connection_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('connection_name', 100);
            $table->string('name', 255);
            $table->string('format', 8);
            $table->longText('target');
            $table->longText('options')->nullable();
            $table->longText('inspection')->nullable();

            $table->string('status', 16);
            $table->boolean('cancel_requested')->default(false);
            $table->string('session_id', 100)->nullable(); // the server session, to interrupt it
            $table->string('file_path', 255)->nullable(); // relative to the imports disk
            $table->unsignedBigInteger('file_bytes')->default(0);
            $table->unsignedBigInteger('received_bytes')->default(0);

            $table->unsignedBigInteger('bytes_read')->default(0);
            $table->unsignedBigInteger('rows_read')->default(0);
            $table->unsignedBigInteger('rows_inserted')->default(0);
            $table->unsignedBigInteger('rows_updated')->default(0);
            $table->unsignedBigInteger('rows_kept')->default(0);
            $table->unsignedBigInteger('rows_bad')->default(0);
            $table->unsignedBigInteger('statements_run')->default(0);
            $table->longText('bad_rows')->nullable();
            $table->json('warnings')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->longText('error_message')->nullable();
            $table->string('rejected_path', 255)->nullable();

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
        Schema::dropIfExists('data_imports');
    }
};
