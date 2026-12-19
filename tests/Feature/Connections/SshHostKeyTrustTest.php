<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Data\Database\Connection\ScannedHostKey;
use App\Enums\Role;
use App\Exceptions\Database\SshTunnelException;
use App\Models\ConnectionProfile;
use App\Models\User;
use App\Services\Database\Ssh\SshHostKeyScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Log\NullLogger;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Host key trust (spec §2): an unknown key stops the test with its fingerprint; the key
 * is stored only after the user confirmed that fingerprint and a fresh scan still shows it.
 */
class SshHostKeyTrustTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

    private const OTHER = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIJdDWt9fDkbXbJpG9vN8yk0u3a8Hc1QK5r1e8xUc0n1Q';

    /** @var list<array{string, array<string, mixed>}> */
    private array $logged = [];

    /** @var list<array{string, int}> */
    private array $scans = [];

    private string $served = self::KEY;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $scans = &$this->scans;
        $served = &$this->served;
        $this->app->instance(SshHostKeyScanner::class, new class($scans, $served) extends SshHostKeyScanner
        {
            /** @param list<array{string, int}> $scans */
            public function __construct(private array &$scans, private string &$served)
            {
                parent::__construct('/usr/bin/ssh', sys_get_temp_dir());
            }

            public function scan(string $address, int $port, int $timeout, string $hostForMessages): ScannedHostKey
            {
                $this->scans[] = [$address, $port];

                if ($this->served === '') {
                    throw new SshTunnelException('ssh_unreachable', 'The SSH server '.$hostForMessages.' could not be reached.');
                }

                return ScannedHostKey::fromLine($this->served);
            }
        });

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

    private function fingerprint(string $line = self::KEY): string
    {
        return ScannedHostKey::fromLine($line)->fingerprint;
    }

    /**
     * @param  array<string, mixed>  $ssh
     * @return array<string, mixed>
     */
    private function payload(array $ssh = []): array
    {
        return [
            'name' => 'Behind a bastion',
            'type' => 'pgsql',
            'host' => '10.0.0.5',
            'port' => 5432,
            'username' => 'app',
            'password' => 'db-pw',
            'database' => 'shop',
            'ssl_mode' => 'prefer',
            'connect_timeout' => 2,
            'ssh' => $ssh + ['enabled' => true, 'host' => '203.0.113.10', 'port' => 22, 'username' => 'tunnel', 'auth' => 'password', 'password' => 'ssh-pw'],
        ];
    }

    private function dba(): User
    {
        return User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    public function test_an_unknown_key_stops_the_test_with_its_fingerprint(): void
    {
        $this->actingAs($this->dba())->postJson('/api/connections/test', $this->payload())->assertOk()
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.errorCode', 'ssh_host_key_unverified')
            ->assertJsonPath('data.hostKey.algorithm', 'ssh-ed25519')
            ->assertJsonPath('data.hostKey.fingerprint', $this->fingerprint());

        $this->assertSame([['203.0.113.10', 22]], $this->scans);
    }

    public function test_a_saved_profile_without_a_key_stops_the_same_way(): void
    {
        $user = $this->dba();
        $id = (int) $this->actingAs($user)->postJson('/api/connections', $this->payload())->assertCreated()->json('data.id');

        $this->actingAs($user)->postJson("/api/connections/{$id}/test")->assertOk()
            ->assertJsonPath('data.errorCode', 'ssh_host_key_unverified')
            ->assertJsonPath('data.hostKey.fingerprint', $this->fingerprint());
    }

    public function test_trusting_a_matching_fingerprint_stores_the_key_on_save(): void
    {
        $user = $this->dba();
        $response = $this->actingAs($user)->postJson('/api/connections', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->assertCreated()
            ->assertJsonPath('data.ssh.hostKey.fingerprint', $this->fingerprint())
            ->assertJsonPath('data.ssh.hostKey.algorithm', 'ssh-ed25519');

        $profile = ConnectionProfile::query()->findOrFail((int) $response->json('data.id'));
        $this->assertSame(self::KEY, $profile->ssh_host_key);
        $this->assertCount(1, $this->scans, 'scanned by the server when saving');

        $trusted = array_values(array_filter($this->logged, static fn (array $entry): bool => $entry[0] === 'connection.ssh_host_key_trusted'));
        $this->assertCount(1, $trusted);
        $this->assertSame($this->fingerprint(), $trusted[0][1]['fingerprint']);
    }

    public function test_trusting_in_the_dialog_uses_the_key_for_that_test_only(): void
    {
        $user = $this->dba();

        // The confirmed key is used: the test goes on to the tunnel (which fails here: no
        // SSH server at 203.0.113.10), and nothing is stored.
        $this->actingAs($user)->postJson('/api/connections/test', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->assertOk()
            ->assertJsonPath('data.success', false)
            ->assertJsonMissingPath('data.hostKey');

        $this->assertNotSame('ssh_host_key_unverified', $this->actingAs($user)->postJson('/api/connections/test', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->json('data.errorCode'));
        $this->assertSame(0, ConnectionProfile::query()->count());
    }

    public function test_a_fingerprint_the_fresh_scan_does_not_show_is_refused(): void
    {
        $user = $this->dba();

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['trusted_fingerprint' => $this->fingerprint(self::OTHER)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssh.trusted_fingerprint' => 'The server now shows another key.']);
        $this->actingAs($user)->postJson('/api/connections/test', $this->payload(['trusted_fingerprint' => $this->fingerprint(self::OTHER)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['ssh.trusted_fingerprint']);

        $this->assertSame(0, ConnectionProfile::query()->count());
    }

    public function test_forget_clears_the_key_and_is_audited(): void
    {
        $user = $this->dba();
        $id = (int) $this->actingAs($user)->postJson('/api/connections', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->assertCreated()->json('data.id');

        $this->actingAs($user)->deleteJson("/api/connections/{$id}/ssh-host-key")->assertOk()
            ->assertJsonPath('data.ssh.hostKey', null);

        $this->assertNull(DB::table('connection_profiles')->where('id', $id)->value('ssh_host_key'));
        $forgotten = array_values(array_filter($this->logged, static fn (array $entry): bool => $entry[0] === 'connection.ssh_host_key_forgotten'));
        $this->assertCount(1, $forgotten);
        $this->assertSame($this->fingerprint(), $forgotten[0][1]['fingerprint']);
    }

    public function test_another_users_profile_is_not_found(): void
    {
        $owner = $this->dba();
        $id = (int) $this->actingAs($owner)->postJson('/api/connections', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->assertCreated()->json('data.id');

        $this->actingAs($this->dba())->deleteJson("/api/connections/{$id}/ssh-host-key")->assertNotFound();
        $this->assertNotNull(DB::table('connection_profiles')->where('id', $id)->value('ssh_host_key'));
    }

    public function test_a_read_only_user_cannot_forget_a_key(): void
    {
        $user = $this->dba();
        $id = (int) $this->actingAs($user)->postJson('/api/connections', $this->payload(['trusted_fingerprint' => $this->fingerprint()]))->assertCreated()->json('data.id');
        $user->forceFill(['role' => Role::ReadOnly->value])->save();

        $this->actingAs($user->refresh())->deleteJson("/api/connections/{$id}/ssh-host-key")->assertForbidden();
    }

    public function test_an_unreachable_ssh_server_is_a_failed_test(): void
    {
        $this->served = '';

        $this->actingAs($this->dba())->postJson('/api/connections/test', $this->payload())->assertOk()
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.errorCode', 'ssh_unreachable');
    }
}
