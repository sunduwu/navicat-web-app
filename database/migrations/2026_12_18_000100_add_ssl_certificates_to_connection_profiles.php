<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uploaded TLS files of a connection (Phase 8A): encrypted PEM text, plus what the
 * dialog may show about the certificates (never the content).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->text('ssl_ca')->nullable()->after('ssl_mode');
            $table->text('ssl_cert')->nullable()->after('ssl_ca');
            $table->text('ssl_key')->nullable()->after('ssl_cert');
            $table->json('ssl_meta')->nullable()->after('ssl_key');
        });
    }

    public function down(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->dropColumn(['ssl_ca', 'ssl_cert', 'ssl_key', 'ssl_meta']);
        });
    }
};
