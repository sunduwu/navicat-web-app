<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\ConnectionConfigFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Log\NullLogger;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\Fixtures\Tls\TestCertificates;
use Tests\TestCase;

/**
 * SSH tunnel settings: stored encrypted, described, never returned (spec §1).
 */
class ConnectionSshSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'ssh-Pa55word with spaces ';

    private const PASSPHRASE = 'key-phrase-777';

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $this->key = TestCertificates::ca()['key'];

        $logger = new class($this->logged) extends NullLogger
        {
            /**
             * @param  list<array{string, array<string, mixed>}>  $entries
             */
            public function __construct(private array &$entries) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->entries[] = [(string) $message, $context];
            }
        };
        Log::shouldReceive('channel')->andReturn($logger);
        Log::shouldReceive('error', 'warning', 'info', 'debug', 'notice', 'critical')->andReturnNull();
    }

    /**
     * @param  array<string, mixed>  $ssh
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $ssh = [], array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Tunnelled PostgreSQL',
            'type' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'username' => 'app',
            'password' => 'db-pw-123',
            'database' => 'shop',
            'ssl_mode' => 'prefer',
            'ssh' => $ssh + [
                'enabled' => true,
                'host' => 'bastion.example.com',
                'port' => 22,
                'username' => 'tunnel',
                'auth' => 'password',
            ],
        ];
    }

    private function dba(): User
    {
        return User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    /**
     * @param  array<string, mixed>  $ssh
     */
    private function create(User $user, array $ssh = ['password' => self::PASSWORD]): int
    {
        return (int) $this->actingAs($user)->postJson('/api/connections', $this->payload($ssh))->assertCreated()->json('data.id');
    }

    private function assertNoSecrets(string $haystack): void
    {
        foreach ([trim(self::PASSWORD), self::PASSPHRASE, 'PRIVATE KEY'] as $needle) {
            $this->assertStringNotContainsString($needle, $haystack);
        }
    }

    public function test_a_password_tunnel_is_stored_encrypted_and_only_described(): void
    {
        $user = $this->dba();
        $response = $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => self::PASSWORD]))->assertCreated();

        $this->assertNoSecrets($response->getContent() ?: '');
        $response->assertJsonPath('data.ssh.enabled', true)
            ->assertJsonPath('data.ssh.host', 'bastion.example.com')
            ->assertJsonPath('data.ssh.username', 'tunnel')
            ->assertJsonPath('data.ssh.auth', 'password')
            ->assertJsonPath('data.ssh.hasPassword', true)
            ->assertJsonPath('data.ssh.hasKey', false)
            ->assertJsonPath('data.ssh.hostKey', null);

        $row = (array) DB::table('connection_profiles')->first();
        $this->assertNoSecrets((string) json_encode($row));
        $this->assertNotNull($row['ssh_password']);

        $profile = ConnectionProfile::query()->findOrFail((int) $response->json('data.id'));
        $ssh = $this->app->make(ConnectionConfigFactory::class)->fromProfile($profile)->ssh;
        $this->assertNotNull($ssh);
        // Used exactly as typed: not trimmed.
        $this->assertSame(self::PASSWORD, $ssh->password());
        $this->assertNull($ssh->privateKey());
        $this->assertNoSecrets(print_r($ssh, true));
        $this->assertNoSecrets((string) json_encode($this->logged));
    }

    public function test_a_key_tunnel_keeps_replaces_and_removes_its_secrets(): void
    {
        $user = $this->dba();
        $id = $this->create($user, ['auth' => 'key', 'private_key' => $this->key, 'passphrase' => self::PASSPHRASE]);

        $this->actingAs($user)->getJson("/api/connections/{$id}")->assertOk()
            ->assertJsonPath('data.ssh.hasKey', true)->assertJsonPath('data.ssh.hasPassphrase', true);

        // Absent: kept.
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['auth' => 'key']))->assertOk()
            ->assertJsonPath('data.ssh.hasKey', true)->assertJsonPath('data.ssh.hasPassphrase', true);

        // Null: removed.
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['auth' => 'key', 'passphrase' => null]))->assertOk()
            ->assertJsonPath('data.ssh.hasKey', true)->assertJsonPath('data.ssh.hasPassphrase', false);

        // Replaced.
        $otherPem = TestCertificates::ca('Other')['key'];
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['auth' => 'key', 'private_key' => $otherPem]))->assertOk();

        $ssh = $this->app->make(ConnectionConfigFactory::class)->fromProfile(ConnectionProfile::query()->findOrFail($id))->ssh;
        $this->assertSame(trim((string) $otherPem)."\n", $ssh?->privateKey());
        $this->assertNull($ssh->password(), 'only the secret of the chosen method is passed on');
    }

    public function test_changing_the_ssh_host_or_port_forgets_the_pinned_key(): void
    {
        $user = $this->dba();
        $id = $this->create($user);
        DB::table('connection_profiles')->where('id', $id)->update(['ssh_host_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIJdD', 'ssh_host_key_fingerprint' => 'SHA256:'.str_repeat('a', 43)]);

        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload())->assertOk()
            ->assertJsonPath('data.ssh.hostKey.algorithm', 'ssh-ed25519');

        // Phase 9A: a changed SSH server needs its secret typed again.
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['port' => 2222, 'password' => self::PASSWORD]))->assertOk()
            ->assertJsonPath('data.ssh.hostKey', null);

        DB::table('connection_profiles')->where('id', $id)->update(['ssh_host_key' => 'ssh-ed25519 AAAA', 'ssh_host_key_fingerprint' => 'SHA256:'.str_repeat('a', 43)]);
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['port' => 2222, 'host' => 'other.example.com', 'password' => self::PASSWORD]))->assertOk()
            ->assertJsonPath('data.ssh.hostKey', null);
    }

    public function test_the_browser_cannot_set_the_host_key(): void
    {
        $user = $this->dba();

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => 'x', 'host_key' => 'ssh-ed25519 AAAA']))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssh']);
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => 'x'], ['ssh_host_key' => 'ssh-ed25519 AAAA']))->assertCreated();

        $this->assertNull(ConnectionProfile::query()->firstOrFail()->ssh_host_key);
    }

    public function test_changes_are_audited_by_name_only(): void
    {
        $user = $this->dba();
        $id = $this->create($user);
        $this->actingAs($user)->putJson("/api/connections/{$id}", $this->payload(['password' => 'a-new-ssh-pw']))->assertOk();

        $updated = array_values(array_filter($this->logged, static fn (array $entry): bool => $entry[0] === 'connection.updated'));
        $this->assertCount(1, $updated);
        $this->assertSame('ssh_password', $updated[0][1]['ssh_changed']);
        $this->assertStringNotContainsString('a-new-ssh-pw', (string) json_encode($this->logged));
        $this->assertNoSecrets((string) json_encode($this->logged));
    }

    public function test_duplicates_copy_and_deletes_remove_them(): void
    {
        $user = $this->dba();
        $id = $this->create($user);

        $copy = (int) $this->actingAs($user)->postJson("/api/connections/{$id}/duplicate")->assertCreated()
            ->assertJsonPath('data.ssh.hasPassword', true)->json('data.id');
        $this->actingAs($user)->deleteJson("/api/connections/{$copy}")->assertSuccessful();

        $this->assertSame(1, DB::table('connection_profiles')->whereNotNull('ssh_password')->count());
    }

    public function test_invalid_settings_are_refused_by_field(): void
    {
        $user = $this->dba();
        $refused = fn (array $ssh, string $field, array $overrides = []) => $this->actingAs($user)
            ->postJson('/api/connections', $this->payload($ssh, $overrides))
            ->assertUnprocessable()->assertJsonValidationErrors([$field]);

        $refused(['private_key' => 'not a key', 'auth' => 'key'], 'ssh.private_key');
        $refused(['private_key' => str_repeat('A', 16385), 'auth' => 'key'], 'ssh.private_key');
        $refused(['auth' => 'password'], 'ssh.password');
        $refused(['auth' => 'key'], 'ssh.private_key');
        $refused(['auth' => 'agent', 'password' => 'x'], 'ssh.auth');
        $refused(['port' => 70000, 'password' => 'x'], 'ssh.port');
        $refused(['host' => null, 'password' => 'x'], 'ssh.host');
        $refused(['trusted_fingerprint' => 'md5:abc', 'password' => 'x'], 'ssh.trusted_fingerprint');
        $refused(['password' => 'x'], 'ssh', ['type' => 'sqlite', 'host' => null, 'port' => null, 'username' => null, 'password' => null, 'database' => null, 'file_path' => 'a.sqlite', 'ssl_mode' => 'disable']);

        $this->assertSame(0, ConnectionProfile::query()->count());
    }

    public function test_verify_full_through_a_tunnel_is_refused_where_the_engine_cannot_check_names(): void
    {
        $user = $this->dba();

        foreach (['mysql', 'mariadb', 'sqlsrv'] as $type) {
            $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => 'x'], ['type' => $type, 'ssl_mode' => 'verify_full', 'name' => 'T '.$type]))
                ->assertUnprocessable()->assertJsonValidationErrors(['ssl_mode'])
                ->assertJsonPath('errors.ssl_mode.0', "Verifying the server's name is not possible through an SSH tunnel on this engine: choose require instead.");
        }

        // PostgreSQL checks the name through the tunnel (verify_full needs its CA).
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => 'x'], ['ssl_mode' => 'verify_full', 'ssl_ca' => TestCertificates::ca()['cert']]))->assertCreated();
        $this->actingAs($user)->postJson('/api/connections', $this->payload(['enabled' => false], ['type' => 'mysql', 'ssl_mode' => 'verify_full', 'name' => 'Direct', 'ssl_ca' => TestCertificates::ca()['cert']]))->assertCreated();
    }

    public function test_values_starting_with_a_dash_are_refused(): void
    {
        $user = $this->dba();

        foreach ([['host' => '-oProxyCommand=calc'], ['username' => '-x'], ['username' => '-oProxyCommand=x']] as $ssh) {
            $this->actingAs($user)->postJson('/api/connections', $this->payload($ssh + ['password' => 'x']))
                ->assertUnprocessable()->assertJsonValidationErrors(['ssh.'.array_key_first($ssh)]);
        }

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => 'x'], ['host' => '-Lfoo']))
            ->assertUnprocessable()->assertJsonValidationErrors(['host']);
    }

    public function test_ssh_can_be_switched_off_for_the_deployment(): void
    {
        config(['database-connections.ssh.enabled' => false]);

        $this->actingAs($this->dba())->postJson('/api/connections', $this->payload(['password' => 'x']))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssh.enabled']);

        $this->actingAs(User::query()->firstOrFail())->postJson('/api/connections', $this->payload(['enabled' => false]))->assertCreated()
            ->assertJsonPath('data.ssh.enabled', false);
    }
}
