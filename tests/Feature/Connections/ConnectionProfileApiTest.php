<?php

declare(strict_types=1);

namespace Tests\Feature\Connections;

use App\Contracts\System\ExtensionInspector;
use App\Enums\Role;
use App\Models\ConnectionProfile;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

/**
 * CRUD, validation, authorization and secret handling of /api/connections.
 * No database server is contacted here (see tests/Integration for that).
 */
class ConnectionProfileApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'S3cret-Pa55word!';

    protected function setUp(): void
    {
        parent::setUp();

        // These tests never contact a server: report every driver extension as loaded so
        // the results do not depend on which PDO extensions this PHP happens to have.
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (): bool => true));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Production MySQL',
            'color' => '#3B82F6',
            'folder' => 'Production',
            'type' => 'mysql',
            'host' => 'db.example.com',
            'port' => 3306,
            'username' => 'app',
            'password' => self::SECRET,
            'database' => 'shop',
            'ssl_mode' => 'prefer',
            'connect_timeout' => 5,
            'query_timeout' => 30,
        ];
    }

    private function dba(): User
    {
        return User::factory()->role(Role::DatabaseAdministrator)->create();
    }

    public function test_guests_cannot_use_the_api(): void
    {
        $this->getJson('/api/connections')
            ->assertUnauthorized()
            ->assertExactJson(['error' => ['code' => 'unauthenticated', 'message' => 'Your session has expired. Sign in again.']]);
    }

    public function test_create_stores_an_encrypted_password_and_never_returns_it(): void
    {
        $user = $this->dba();

        $response = $this->actingAs($user)->postJson('/api/connections', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Production MySQL')
            ->assertJsonPath('data.type', 'mysql')
            ->assertJsonPath('data.color', '#3b82f6')
            ->assertJsonPath('data.hasPassword', true)
            ->assertJsonPath('data.state.status', 'disconnected')
            ->assertJsonMissingPath('data.password');

        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());

        $raw = DB::table('connection_profiles')->value('password');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString(self::SECRET, $raw, 'The password must be encrypted at rest.');
        $this->assertSame(self::SECRET, ConnectionProfile::query()->sole()->password, 'The ciphertext decrypts to the password.');
        $this->assertSame($user->id, ConnectionProfile::query()->sole()->user_id);
    }

    public function test_index_lists_only_the_users_own_connections(): void
    {
        $user = $this->dba();
        ConnectionProfile::factory()->for($user)->withPassword(self::SECRET)->create(['name' => 'Mine']);
        ConnectionProfile::factory()->withPassword('other-secret')->create(['name' => 'Someone else']);

        $response = $this->actingAs($user)->getJson('/api/connections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mine');

        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $this->assertStringNotContainsString('other-secret', (string) $response->getContent());
    }

    public function test_workspace_page_lists_connections_without_secrets(): void
    {
        $user = $this->dba();
        ConnectionProfile::factory()->for($user)->withPassword(self::SECRET)->create(['name' => 'Mine']);

        $html = (string) $this->actingAs($user)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('Mine', $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringNotContainsString((string) DB::table('connection_profiles')->value('password'), $html, 'Not even the ciphertext is sent.');
    }

    public function test_other_users_connections_are_not_found_for_every_action(): void
    {
        $owner = $this->dba();
        $profile = ConnectionProfile::factory()->for($owner)->create();
        $intruder = User::factory()->role(Role::SuperAdministrator)->create();

        $this->actingAs($intruder);

        $this->getJson("/api/connections/{$profile->id}")->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->putJson("/api/connections/{$profile->id}", $this->payload())->assertNotFound();
        $this->deleteJson("/api/connections/{$profile->id}")->assertNotFound();
        $this->postJson("/api/connections/{$profile->id}/duplicate")->assertNotFound();
        $this->postJson("/api/connections/{$profile->id}/test")->assertNotFound();
        $this->postJson("/api/connections/{$profile->id}/connect")->assertNotFound();
        $this->postJson("/api/connections/{$profile->id}/reconnect")->assertNotFound();
        $this->postJson("/api/connections/{$profile->id}/disconnect")->assertNotFound();
        $this->postJson('/api/connections/test', $this->payload(['connection_id' => $profile->id]))->assertNotFound();

        $this->assertModelExists($profile);
    }

    public function test_non_numeric_ids_are_not_found(): void
    {
        $this->actingAs($this->dba())->getJson('/api/connections/1%20OR%201=1')->assertNotFound();
    }

    public function test_roles_without_manage_permission_cannot_create_or_change_connections(): void
    {
        foreach ([Role::Developer, Role::ReadOnly] as $role) {
            $user = User::factory()->role($role)->create();
            $profile = ConnectionProfile::factory()->for($user)->create();

            $this->actingAs($user)->postJson('/api/connections', $this->payload())->assertForbidden()->assertJsonPath('error.code', 'forbidden');
            $this->actingAs($user)->putJson("/api/connections/{$profile->id}", $this->payload())->assertForbidden();
            $this->actingAs($user)->deleteJson("/api/connections/{$profile->id}")->assertForbidden();
            $this->actingAs($user)->postJson('/api/connections/test', $this->payload())->assertForbidden();

            // ...but may list and use their own.
            $this->actingAs($user)->getJson('/api/connections')->assertOk()->assertJsonCount(1, 'data');
            $this->actingAs($user)->postJson("/api/connections/{$profile->id}/disconnect")->assertOk();
        }
    }

    public function test_deactivated_users_are_rejected(): void
    {
        $user = $this->dba();
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)->getJson('/api/connections')->assertStatus(401);
    }

    public function test_update_keeps_the_password_when_left_blank_and_replaces_or_clears_it_explicitly(): void
    {
        $user = $this->dba();
        $profile = ConnectionProfile::factory()->for($user)->withPassword(self::SECRET)->create();

        $this->actingAs($user)->putJson("/api/connections/{$profile->id}", $this->payload(['name' => 'Renamed', 'password' => '']))
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.hasPassword', true);
        $this->assertSame(self::SECRET, $profile->refresh()->password);

        $this->putJson("/api/connections/{$profile->id}", $this->payload(['password' => 'new-secret']))->assertOk();
        $this->assertSame('new-secret', $profile->refresh()->password);

        $this->putJson("/api/connections/{$profile->id}", $this->payload(['password' => null, 'clear_password' => true]))
            ->assertOk()
            ->assertJsonPath('data.hasPassword', false);
        $this->assertNull($profile->refresh()->password);
    }

    public function test_passwords_are_not_trimmed(): void
    {
        $user = $this->dba();

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['password' => '  spaced  ']))->assertCreated();

        $this->assertSame('  spaced  ', ConnectionProfile::query()->sole()->password);
    }

    public function test_an_undecryptable_password_is_reported_safely(): void
    {
        $user = $this->dba();
        $id = (int) $this->actingAs($user)->postJson('/api/connections', $this->payload())->assertCreated()->json('data.id');

        // Simulates a changed encryption key / tampered ciphertext.
        $raw = (string) DB::table('connection_profiles')->value('password');
        DB::table('connection_profiles')->where('id', $id)->update(['password' => substr($raw, 0, -8).'AAAAAAA=']);

        $this->getJson('/api/connections')->assertOk()->assertJsonPath('data.0.hasPassword', true);

        foreach (["/api/connections/{$id}/test", "/api/connections/{$id}/connect"] as $uri) {
            $response = $this->postJson($uri)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'credential_unavailable');

            $this->assertStringNotContainsString($raw, (string) $response->getContent());
        }

        $this->postJson('/api/connections/test', $this->payload(['password' => null, 'connection_id' => $id]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'credential_unavailable');

        // Entering the password again repairs the profile.
        $this->putJson("/api/connections/{$id}", $this->payload())->assertOk();
        $this->assertSame(self::SECRET, ConnectionProfile::query()->findOrFail($id)->password);
    }

    public function test_delete_removes_the_profile(): void
    {
        $user = $this->dba();
        $profile = ConnectionProfile::factory()->for($user)->create();

        $this->actingAs($user)->deleteJson("/api/connections/{$profile->id}")->assertNoContent();

        $this->assertModelMissing($profile);
    }

    public function test_duplicate_copies_settings_and_encrypted_password_with_a_unique_name(): void
    {
        $user = $this->dba();
        $profile = ConnectionProfile::factory()->for($user)->withPassword(self::SECRET)->create(['name' => 'Main']);

        $this->actingAs($user)->postJson("/api/connections/{$profile->id}/duplicate")->assertCreated()->assertJsonPath('data.name', 'Main (copy)');
        $this->postJson("/api/connections/{$profile->id}/duplicate")->assertCreated()->assertJsonPath('data.name', 'Main (copy 2)');

        $copy = ConnectionProfile::query()->where('name', 'Main (copy)')->sole();
        $this->assertSame(self::SECRET, $copy->password);
        $this->assertSame($profile->host, $copy->host);
    }

    public function test_multiple_profiles_and_unique_names_per_user(): void
    {
        $user = $this->dba();
        $other = $this->dba();

        $this->actingAs($user)->postJson('/api/connections', $this->payload(['name' => 'A']))->assertCreated();
        $this->postJson('/api/connections', $this->payload(['name' => 'B', 'type' => 'pgsql', 'port' => 5432, 'ssl_mode' => 'require']))->assertCreated();
        $this->postJson('/api/connections', $this->payload(['name' => 'A']))->assertUnprocessable()->assertJsonValidationErrors('name');

        // Names are unique per owner only.
        $this->actingAs($other)->postJson('/api/connections', $this->payload(['name' => 'A']))->assertCreated();

        $this->assertSame(2, ConnectionProfile::query()->where('user_id', $user->id)->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'unknown engine' => [['type' => 'mongodb'], 'type'],
            'planned engine' => [['type' => 'oracle'], 'type'],
            'port out of range' => [['port' => 70000], 'port'],
            'host with DSN injection' => [['host' => 'db;dbname=other'], 'host'],
            'host with path' => [['host' => 'db.example.com/x'], 'host'],
            'missing host' => [['host' => ''], 'host'],
            'database with separator' => [['database' => 'shop;unix_socket=/tmp/x'], 'database'],
            'username with quote' => [['username' => "a'b"], 'username'],
            'bad colour' => [['color' => 'red'], 'color'],
            'timeout too long' => [['connect_timeout' => 9999], 'connect_timeout'],
            'mysql verify without a CA' => [['ssl_mode' => 'verify_full'], 'ssl_ca'],
            'mysql verify_ca (mysqlnd always checks the host)' => [['ssl_mode' => 'verify_ca'], 'ssl_mode'],
            'file path on server engine' => [['file_path' => 'x.sqlite'], 'file_path'],
            'control character in name' => [['name' => "bad\x07name"], 'name'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_settings_are_rejected(array $overrides, string $field): void
    {
        $this->actingAs($this->dba())
            ->postJson('/api/connections', $this->payload($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('connection_profiles', 0);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidSqlitePaths(): array
    {
        return [
            'parent traversal' => ['../database/database.sqlite'],
            'nested traversal' => ['a/../../x.sqlite'],
            'absolute unix' => ['/etc/passwd'],
            'absolute windows' => ['C:\\Windows\\win.ini'],
            'stream wrapper' => ['phar://x.sqlite'],
            'memory' => [':memory:'],
        ];
    }

    #[DataProvider('invalidSqlitePaths')]
    public function test_sqlite_paths_must_stay_inside_the_allowed_directory(string $path): void
    {
        $this->actingAs($this->dba())
            ->postJson('/api/connections', ['name' => 'Local', 'type' => 'sqlite', 'file_path' => $path])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file_path');
    }

    public function test_sqlite_profile_ignores_network_fields(): void
    {
        $this->actingAs($this->dba())
            ->postJson('/api/connections', ['name' => 'Local', 'type' => 'sqlite', 'file_path' => 'reports/app.sqlite', 'host' => 'db.example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('host');

        $this->postJson('/api/connections', ['name' => 'Local', 'type' => 'sqlite', 'file_path' => 'reports/app.sqlite'])
            ->assertCreated()
            ->assertJsonPath('data.filePath', 'reports/app.sqlite')
            ->assertJsonPath('data.host', null)
            ->assertJsonPath('data.sslMode', 'disable');
    }

    public function test_csrf_is_enforced_on_the_api(): void
    {
        // The test framework disables CSRF by default; re-enable it for this request.
        $this->withMiddleware(ValidateCsrfToken::class);

        $this->actingAs($this->dba());
        $this->app->instance('env', 'local'); // CSRF middleware skips the "testing" environment

        $this->postJson('/api/connections', $this->payload())->assertStatus(419)->assertJsonPath('error.code', 'csrf_mismatch');
    }
}
