<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named SQL scripts saved from the query editor (Phase 4), owned by one user and
 * optionally tied to a connection and database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_queries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connection_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('database', 255)->nullable();
            $table->string('name', 150);
            $table->longText('sql');
            $table->timestamps();

            $table->index(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_queries');
    }
};
