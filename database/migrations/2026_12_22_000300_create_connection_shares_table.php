<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9A: an owner shares a saved connection with chosen users, read-only or read-write.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connection_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connection_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('access', 8);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['connection_profile_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_shares');
    }
};
