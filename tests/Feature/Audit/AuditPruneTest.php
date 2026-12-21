<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class AuditPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_removes_rows_older_than_the_retention_and_records_itself(): void
    {
        config(['audit.retention_days' => 30]);
        AuditLog::query()->insert([
            ['action' => 'old.one', 'occurred_at' => now()->subDays(31), 'context' => '{}'],
            ['action' => 'old.two', 'occurred_at' => now()->subDays(90), 'context' => '{}'],
            ['action' => 'recent', 'occurred_at' => now()->subDays(29), 'context' => '{}'],
        ]);

        $command = $this->artisan('audit:prune');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();

        $this->assertSame(['audit.pruned', 'recent'], AuditLog::query()->orderBy('action')->pluck('action')->all());
        $this->assertSame(['removed' => 2, 'retention_days' => 30], AuditLog::query()->where('action', 'audit.pruned')->sole()->context);
    }

    public function test_sign_in_and_password_change_are_recorded(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'whatever']);
        $this->post('/login', ['email' => $user->email, 'password' => 'old-password'])->assertRedirect();
        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'old-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ]);

        $actions = AuditLog::query()->orderBy('id')->pluck('action')->all();
        $this->assertContains('auth.login', $actions);
        $this->assertContains('auth.password_changed', $actions);
        $this->assertContains('auth.failed', $actions);
        $this->assertSame($user->id, AuditLog::query()->where('action', 'auth.login')->value('user_id'));
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $command = $this->artisan('schedule:list');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('audit:prune')->assertSuccessful()->run();
    }
}
