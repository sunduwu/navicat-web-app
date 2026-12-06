<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/')
            ->put('/settings/password', [
                'current_password' => 'password',
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/')
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('new-secure-password', (string) $user->fresh()?->password));
    }

    public function test_correct_current_password_is_required(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/')
            ->put('/settings/password', [
                'current_password' => 'wrong-password',
                'password' => 'new-secure-password',
                'password_confirmation' => 'new-secure-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('password', (string) $user->fresh()?->password));
    }

    public function test_new_password_must_be_confirmed_and_different(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('/')
            ->put('/settings/password', [
                'current_password' => 'password',
                'password' => 'password',
                'password_confirmation' => 'mismatch',
            ])
            ->assertSessionHasErrors('password');
    }

    public function test_guests_cannot_update_passwords(): void
    {
        $this->put('/settings/password', [])->assertRedirect(route('login'));
    }
}
