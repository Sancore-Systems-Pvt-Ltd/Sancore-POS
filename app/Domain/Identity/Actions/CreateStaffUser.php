<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Services\IdentityAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

final class CreateStaffUser
{
    public function __construct(private readonly IdentityAudit $audit) {}

    public function handle(int $actorId, array $data): User
    {
        $user = DB::transaction(function () use ($actorId, $data): User {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => strtolower($data['email']),
                'password' => Str::password(40),
                'active' => true,
            ]);

            $this->audit->record($actorId, 'user_created', $user->id, ['fields' => ['name', 'email']]);

            return $user;
        }, 3);

        Password::sendResetLink(['email' => $user->email]);

        return $user;
    }
}
