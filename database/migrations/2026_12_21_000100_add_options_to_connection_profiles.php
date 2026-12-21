<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additional engine parameters of a profile (CLAUDE.md §4). Phase 8C stores Oracle's
 * "connect by" choice (service name or SID) here; nothing secret goes in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->json('options')->nullable()->after('query_timeout');
        });
    }

    public function down(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->dropColumn('options');
        });
    }
};
