<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SQL run from the query editor, per user (Phase 4). The SQL text is the user's own
 * data and stays in the application database; it is never written to log files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('query_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Kept when the connection is deleted, with the name it had then.
            $table->foreignId('connection_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('connection_name', 100);
            $table->string('database', 255)->nullable();

            $table->longText('sql');
            $table->boolean('sql_truncated')->default(false);
            $table->unsignedInteger('statement_count');
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('status', 16); // success | error | cancelled
            $table->text('error_message')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->unsignedBigInteger('affected_rows')->nullable();
            $table->timestamp('created_at');

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'connection_profile_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('query_history');
    }
};
