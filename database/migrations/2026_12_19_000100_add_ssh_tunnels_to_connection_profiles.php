<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SSH tunnel settings of a connection (Phase 8B). The password, private key and
 * passphrase are encrypted; the pinned host key is public and stored as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->boolean('ssh_enabled')->default(false)->after('ssl_meta');
            $table->string('ssh_host', 253)->nullable()->after('ssh_enabled');
            $table->unsignedInteger('ssh_port')->default(22)->after('ssh_host');
            $table->string('ssh_username', 64)->nullable()->after('ssh_port');
            $table->string('ssh_auth', 16)->nullable()->after('ssh_username');
            $table->text('ssh_password')->nullable()->after('ssh_auth');
            $table->text('ssh_private_key')->nullable()->after('ssh_password');
            $table->text('ssh_passphrase')->nullable()->after('ssh_private_key');
            $table->text('ssh_host_key')->nullable()->after('ssh_passphrase');
            $table->string('ssh_host_key_fingerprint', 80)->nullable()->after('ssh_host_key');
        });
    }

    public function down(): void
    {
        Schema::table('connection_profiles', function (Blueprint $table): void {
            $table->dropColumn(['ssh_enabled', 'ssh_host', 'ssh_port', 'ssh_username', 'ssh_auth', 'ssh_password', 'ssh_private_key', 'ssh_passphrase', 'ssh_host_key', 'ssh_host_key_fingerprint']);
        });
    }
};
