<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9A: the queryable audit log. Rows are only inserted by the app; the retention
 * prune (audit:prune) is the one thing that removes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('occurred_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('ip', 45)->nullable();
            // No foreign key: entries outlive the connections they mention.
            $table->unsignedBigInteger('connection_profile_id')->nullable();
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('context');

            $table->index('occurred_at');
            $table->index(['user_id', 'occurred_at']);
            $table->index('action');
            $table->index('connection_profile_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
