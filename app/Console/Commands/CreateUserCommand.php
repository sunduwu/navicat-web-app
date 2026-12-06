<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Creates an application user. Public self-registration is intentionally disabled;
 * this command bootstraps the first Super Administrator.
 */
class CreateUserCommand extends Command
{
    protected $signature = 'app:create-user
        {email : Login e-mail address}
        {--name= : Display name}
        {--role=read_only : One of super_admin, admin, dba, developer, read_only}
        {--password= : Password (omit to be prompted securely; avoid in shared shells)}';

    protected $description = 'Create an application user with the given role';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $name = (string) ($this->option('name') ?: $this->ask('Display name', strstr($email, '@', true) ?: $email));
        $password = $this->option('password');

        if (! is_string($password) || $password === '') {
            $password = (string) $this->secret('Password');
            $confirmation = (string) $this->secret('Confirm password');

            if (! hash_equals($password, $confirmation)) {
                $this->error('Passwords do not match.');

                return self::FAILURE;
            }
        }

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'role' => $this->option('role'), 'password' => $password],
            [
                'email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
                'name' => ['required', 'string', 'max:255'],
                'role' => ['required', Rule::enum(Role::class)],
                'password' => ['required', 'string', Password::defaults()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $role = Role::from((string) $this->option('role'));

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->role = $role;
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->save();

        $this->info(sprintf('Created %s <%s> with role "%s".', $user->name, $user->email, $role->label()));

        return self::SUCCESS;
    }
}
