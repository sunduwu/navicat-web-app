<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * Phase 9A: a saved password is never sent to a server or user it was not typed for.
 * Changing where a connection points requires typing the secret again.
 */
class TargetChangeNeedsPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'S3cretDbPassw0rd';

    private const SSH_SECRET = 'ssh-Pa55word';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
        $this->owner = User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $ssh
     * @return array<string, mixed>
     */
    private function payload(array $overrides = [], ?array $ssh = null): array
    {
        return $overrides + [
            'name' => 'Production PostgreSQL',
            'type' => 'pgsql',
            'host' => 'db.example.com',
            'port' => 5432,
            'username' => 'app',
            'password' => '',
            'database' => 'shop',
            'ssl_mode' => 'prefer',
        ] + ($ssh === null ? [] : ['ssh' => $ssh + ['enabled' => true, 'host' => 'bastion.example.com', 'port' => 22, 'username' => 'tunnel', 'auth' => 'password']]);
    }

    private function create(bool $ssh = false): int
    {
        return (int) $this->actingAs($this->owner)
            ->postJson('/api/connections', $this->payload(['password' => self::SECRET], $ssh ? ['password' => self::SSH_SECRET] : null))
            ->assertCreated()->json('data.id');
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function targets(): array
    {
        return [
            'host' => ['host', 'evil.example.net'],
            'port' => ['port', 6543],
            'type' => ['type', 'cockroachdb'],
            'username' => ['username', 'postgres'],
        ];
    }

    #[DataProvider('targets')]
    public function test_changing_the_target_requires_the_password_again(string $field, mixed $value): void
    {
        $id = $this->create();

        $this->putJson("/api/connections/{$id}", $this->payload([$field => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'Type the password again: the server or user name changed.']);
        $this->assertSame('db.example.com', ConnectionProfile::query()->findOrFail($id)->host);

        $this->putJson("/api/connections/{$id}", $this->payload([$field => $value, 'password' => self::SECRET]))->assertOk();
        $this->assertSame(self::SECRET, ConnectionProfile::query()->findOrFail($id)->password);
    }

    public function test_other_changes_keep_the_saved_password(): void
    {
        $id = $this->create();

        $this->putJson("/api/connections/{$id}", $this->payload(['name' => 'Renamed', 'database' => 'reports']))->assertOk();
        $this->assertSame(self::SECRET, ConnectionProfile::query()->findOrFail($id)->password);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function sshTargets(): array
    {
        return ['ssh host' => ['host', 'other-bastion.example.com'], 'ssh port' => ['port', 2222], 'ssh user' => ['username', 'root']];
    }

    #[DataProvider('sshTargets')]
    public function test_changing_the_ssh_target_requires_the_ssh_secret_again(string $field, mixed $value): void
    {
        $id = $this->create(ssh: true);

        $this->putJson("/api/connections/{$id}", $this->payload([], [$field => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ssh.password' => 'Type the SSH password or key again: the SSH server or user name changed.']);

        // A new tunnel is also a new target for the database password.
        $this->putJson("/api/connections/{$id}", $this->payload(['password' => self::SECRET], [$field => $value, 'password' => self::SSH_SECRET]))->assertOk();
    }

    /**
     * The SSH server decides where host:port leads, so a new tunnel is a new target for the
     * database password too (review finding: the password could be sent through an SSH
     * server of the editor's choosing).
     *
     * @return array<string, array{bool, array<string, mixed>}>
     */
    public static function tunnelChanges(): array
    {
        return [
            'ssh host, with the ssh secret typed' => [true, ['host' => 'my-bastion.example.net', 'password' => self::SSH_SECRET]],
            'ssh port, with the ssh secret typed' => [true, ['port' => 2222, 'password' => self::SSH_SECRET]],
            'ssh user, with the ssh secret typed' => [true, ['username' => 'root', 'password' => self::SSH_SECRET]],
            'tunnel turned on' => [false, ['host' => 'my-bastion.example.net', 'password' => 'mine']],
            'tunnel turned off' => [true, ['enabled' => false]],
        ];
    }

    /**
     * @param  array<string, mixed>  $ssh
     */
    #[DataProvider('tunnelChanges')]
    public function test_changing_the_tunnel_requires_the_database_password_again(bool $hadTunnel, array $ssh): void
    {
        $id = $this->create(ssh: $hadTunnel);

        $this->putJson("/api/connections/{$id}", $this->payload([], $ssh))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'Type the password again: the server or user name changed.']);

        $this->postJson('/api/connections/test', $this->payload(['connection_id' => $id, 'password' => null], $ssh))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'Type the password again: the server or user name changed.']);

        $this->putJson("/api/connections/{$id}", $this->payload(['password' => self::SECRET], $ssh))->assertOk();
    }

    public function test_testing_new_settings_of_a_saved_connection_follows_the_same_rule(): void
    {
        $id = $this->create();

        $this->postJson('/api/connections/test', $this->payload(['connection_id' => $id, 'host' => 'evil.example.net', 'password' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'Type the password again: the server or user name changed.']);
    }
}
