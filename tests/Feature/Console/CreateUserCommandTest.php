<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    public function test_it_creates_a_user_with_the_given_role(): void
    {
        $this->command('app:create-user', [
            'email' => 'Admin@Example.com',
            '--name' => 'Admin',
            '--role' => 'super_admin',
            '--password' => 'correct-horse-battery',
        ])->assertSuccessful();

        $user = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $this->assertSame(Role::SuperAdministrator, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check('correct-horse-battery', $user->password));
    }

    public function test_it_prompts_for_password_when_not_given(): void
    {
        $this->command('app:create-user', ['email' => 'dev@example.com', '--name' => 'Dev', '--role' => 'developer'])
            ->expectsQuestion('Password', 'secret-password')
            ->expectsQuestion('Confirm password', 'secret-password')
            ->assertSuccessful();

        $this->assertSame(Role::Developer, User::query()->where('email', 'dev@example.com')->firstOrFail()->role);
    }

    public function test_it_rejects_mismatched_password_confirmation(): void
    {
        $this->command('app:create-user', ['email' => 'dev@example.com', '--name' => 'Dev'])
            ->expectsQuestion('Password', 'secret-password')
            ->expectsQuestion('Confirm password', 'other-password')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_rejects_unknown_roles_and_duplicate_emails(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->command('app:create-user', [
            'email' => 'new@example.com', '--name' => 'X', '--role' => 'root', '--password' => 'long-enough-password',
        ])->assertFailed();

        $this->command('app:create-user', [
            'email' => 'taken@example.com', '--name' => 'X', '--password' => 'long-enough-password',
        ])->assertFailed();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_default_role_is_read_only(): void
    {
        $this->command('app:create-user', [
            'email' => 'viewer@example.com', '--name' => 'Viewer', '--password' => 'long-enough-password',
        ])->assertSuccessful();

        $this->assertSame(Role::ReadOnly, User::query()->where('email', 'viewer@example.com')->firstOrFail()->role);
    }
}
