<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DatabaseType;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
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
                    ->where('driverRegistered', false)
                    ->where('available', false)
                    ->where('plannedPhase', 2)
                    ->etc())
                ->where('connections', []));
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
                ])
                ->where('auth.permissions', ['structure.view', 'sql.execute', 'records.modify', 'data.export'])
                ->has('app.name')
                ->has('app.version'));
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
