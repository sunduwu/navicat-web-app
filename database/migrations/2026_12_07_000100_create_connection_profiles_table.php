<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved database connection profiles (CLAUDE.md §4). Each profile belongs to exactly
 * one user. The password column holds ciphertext produced by
 * CredentialEncryptionService and is never selected into API responses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connection_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('name', 100);
            $table->string('color', 7)->nullable();
            $table->string('folder', 100)->nullable();

            $table->string('type', 32);
            $table->string('host', 253)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('username', 128)->nullable();
            $table->text('password')->nullable();
            $table->string('database', 128)->nullable();
            // SQLite: path relative to the first allowed SQLite directory.
            $table->string('file_path', 255)->nullable();

            $table->string('ssl_mode', 16)->default('prefer');
            $table->unsignedSmallInteger('connect_timeout')->default(10);
            $table->unsignedSmallInteger('query_timeout')->default(30);

            // Outcome of the last test/connect, sanitized (never credentials).
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->string('server_version', 255)->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'name']);
            $table->index(['user_id', 'folder']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_profiles');
    }
};
