<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\System\ExtensionInspector;
use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\System\CallbackExtensionInspector;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_workspace_renders_engines_and_no_connections(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Workspace/Index')
                ->has('engines', count(DatabaseType::cases()))
                ->has('engines.0', fn (Assert $engine) => $engine
                    ->where('type', 'mysql')
                    ->where('driverRegistered', true)
                    ->where('extensionLoaded', extension_loaded('pdo_mysql'))
                    ->where('available', extension_loaded('pdo_mysql'))
                    ->where('plannedPhase', 2)
                    ->etc())
                ->where('connections', []));
    }

    public function test_engine_with_missing_extension_is_reported_unavailable(): void
    {
        $this->app->instance(ExtensionInspector::class, new CallbackExtensionInspector(static fn (string $ext): bool => $ext !== 'pdo_pgsql'));

        $types = array_map(static fn (DatabaseType $type): string => $type->value, DatabaseType::cases());
        $pgsql = array_search('pgsql', $types, true);
        $oracle = array_search('oracle', $types, true);

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where("engines.{$pgsql}.type", 'pgsql')
                ->where("engines.{$pgsql}.driverRegistered", true)
                ->where("engines.{$pgsql}.extensionLoaded", false)
                ->where("engines.{$pgsql}.available", false)
                ->where("engines.{$oracle}.type", 'oracle')
                // Phase 8C: every engine has a driver now; Oracle needs pdo_oci (loaded here).
                ->where("engines.{$oracle}.driverRegistered", true)
                ->where("engines.{$oracle}.requiredExtension", 'pdo_oci')
                ->where("engines.{$oracle}.available", true)
                ->where("engines.{$oracle}.verified", false));
    }

    public function test_shared_auth_props_expose_no_secrets(): void
    {
        $user = User::factory()->role(Role::Developer)->create();

        $this->actingAs($user)
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user', [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => 'developer',
                    'roleLabel' => 'Developer',
                    'mustChangePassword' => false,
                    'passwordResetByAdmin' => false,
                ])
                ->where('auth.permissions', ['structure.view', 'sql.execute', 'records.modify', 'data.export'])
                ->has('app.name')
                ->has('app.version')
                ->where('editor.defaultMaxRows', 1000)
                ->where('editor.hardMaxRows', 50000)
                ->has('editor.maxScriptBytes'));
    }

    public function test_page_html_does_not_contain_password_hash(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get('/')->getContent();

        $this->assertIsString($html);
        $this->assertStringNotContainsString((string) $user->getAuthPassword(), $html);
        $this->assertStringNotContainsString('remember_token', $html);
    }

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertOk();

        $user->forceFill(['is_active' => false])->save();

        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
