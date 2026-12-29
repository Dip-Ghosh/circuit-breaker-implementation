<?php

namespace App\Console\Commands;

use App\Application\Identity\JwtAuthService;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Creates (or promotes) a staff account without demo seed data.
 * The password is read from a hidden prompt, or from ADMIN_PASSWORD for
 * non-interactive provisioning, so it never appears in shell history.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'ecommerce:create-admin
        {email : Email address of the staff member}
        {--name= : Display name (defaults to the part of the email before @)}
        {--role=Super Admin : One of the roles in config/ecommerce.php}';

    protected $description = 'Create or promote a staff account with a role (use this instead of demo seeds in production).';

    public function handle(JwtAuthService $auth): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');
        $name = (string) ($this->option('name') ?: strstr($email, '@', true));

        if (! in_array($role, config('ecommerce.roles'), true)) {
            $this->error("Unknown role \"{$role}\". Choose one of: ".implode(', ', config('ecommerce.roles')));

            return self::FAILURE;
        }

        $password = (string) (getenv('ADMIN_PASSWORD') ?: $this->secret('Password'));

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email'], 'password' => ['required', Password::defaults()]],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $this->callSilently('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);

        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => $user->exists ? $user->name : $name,
            'password' => Hash::make($password),
            'is_banned' => false,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $user->syncRoles([$role]);

        // Existing tokens carry the old roles: revoke every session.
        if (! $user->wasRecentlyCreated) {
            $auth->revokeAllUserSessions($user);
        }

        $this->info(($user->wasRecentlyCreated ? 'Created' : 'Updated')." {$email} with role \"{$role}\".");

        return self::SUCCESS;
    }
}
