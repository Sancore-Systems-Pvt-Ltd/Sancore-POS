<?php

namespace App\Console\Commands;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\IdentityAudit;
use App\Models\User;
use Database\Seeders\IdentitySeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Provisions an administrator on a new install, where nobody can sign in to create one. The password is typed at a
 * hidden prompt (never a command-line argument, which would land in shell history), or a reset link is emailed.
 * Roles and permissions are seeded first if missing; the demo DatabaseSeeder is never run.
 */
final class PosCreateAdmin extends Command
{
    protected $signature = 'pos:create-admin
        {email : Administrator email address}
        {--name= : Display name (asked for when omitted)}
        {--send-reset-link : Email a password reset link instead of typing a password (mail must be configured)}
        {--existing : Grant the Administrator role to an existing active account instead of creating one}';

    protected $description = 'Create the first administrator account, or grant the Administrator role to an existing account';

    public function handle(IdentityAudit $audit): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails()) {
            $this->error('Enter a valid email address.');

            return self::FAILURE;
        }

        if (! DB::table('roles')->where('code', RoleCode::Administrator->value)->exists()) {
            $this->info('Seeding roles and permissions.');
            $this->callSilently('db:seed', ['--class' => IdentitySeeder::class, '--force' => true]);
        }
        $roleId = DB::table('roles')->where('code', RoleCode::Administrator->value)->value('id');

        $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing !== null && ! $this->option('existing')) {
            $this->error('An account with that email already exists. Use --existing to grant it the Administrator role.');

            return self::FAILURE;
        }
        if ($existing === null && $this->option('existing')) {
            $this->error('No account with that email exists.');

            return self::FAILURE;
        }
        if ($existing !== null && ! $existing->active) {
            $this->error('That account is deactivated. Reactivate it before granting the Administrator role.');

            return self::FAILURE;
        }

        $password = null;
        if ($existing === null && ! $this->option('send-reset-link')) {
            $password = $this->askPassword();
            if ($password === null) {
                return self::FAILURE;
            }
        }
        $name = $existing?->name ?? trim((string) ($this->option('name') ?: $this->ask('Display name', 'Administrator')));

        $user = DB::transaction(function () use ($existing, $email, $name, $password, $roleId, $audit): User {
            $user = $existing ?? User::query()->create([
                'name' => $name,
                'email' => $email,
                // A random password nobody knows until the reset link is used.
                'password' => $password ?? Str::password(40),
                'active' => true,
            ]);
            if ($existing === null) {
                $audit->record(null, 'user_created', $user->id, ['fields' => ['name', 'email'], 'source' => 'console']);
            }
            $assignment = DB::table('role_assignments')->where(['user_id' => $user->id, 'role_id' => $roleId]);
            if (! $assignment->exists()) {
                $assignment->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);
                $audit->record(null, 'role_assigned', $user->id, ['role' => RoleCode::Administrator->value, 'source' => 'console']);
            }

            return $user;
        }, 3);

        if ($existing === null && $this->option('send-reset-link')) {
            $status = Password::sendResetLink(['email' => $user->email]);
            if ($status !== Password::RESET_LINK_SENT) {
                $this->warn('The account was created but the reset link could not be sent ('.__($status).'). Check the mail settings and use "Forgot password" on the sign-in page.');

                return self::SUCCESS;
            }
            $this->info('A password reset link was sent to '.$user->email.'. It expires in 15 minutes.');
        }

        $this->info(($existing === null ? 'Created administrator ' : 'Granted the Administrator role to ').$user->email.'.');
        $this->line('Sign in and set up two-factor authentication before adding staff.');

        return self::SUCCESS;
    }

    private function askPassword(): ?string
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $password = (string) $this->secret('Password (hidden)');
            $confirmation = (string) $this->secret('Confirm password');
            $validator = Validator::make(
                ['password' => $password, 'password_confirmation' => $confirmation],
                ['password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->numbers()]],
            );
            if (! $validator->fails()) {
                return $password;
            }
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
        }
        $this->error('No password was set.');

        return null;
    }
}
