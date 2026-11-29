<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\IdentityAudit;
use App\Domain\Identity\Services\SessionService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class ChangeUserStatus
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly IdentityAudit $audit,
    ) {}

    public function handle(User $actor, int $userId, bool $active): User
    {
        return DB::transaction(function () use ($actor, $userId, $active): User {
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            if (! $active && $actor->id === $user->id) {
                throw new BusinessRuleException('You cannot deactivate your own account.');
            }

            if (! $active && $this->isLastActiveAdministrator($user)) {
                throw new BusinessRuleException('The final active administrator cannot be deactivated.');
            }

            if ($user->active === $active) {
                return $user;
            }

            $user->forceFill([
                'active' => $active,
                'deactivated_at' => $active ? null : now(),
                'deactivated_by' => $active ? null : $actor->id,
            ])->save();

            if (! $active) {
                $this->sessions->revokeAll($user, $actor->id);
            }

            $this->audit->record(
                $actor->id,
                $active ? 'user_activated' : 'user_deactivated',
                $user->id,
            );

            return $user;
        }, 3);
    }

    private function isLastActiveAdministrator(User $user): bool
    {
        $isAdministrator = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $user->id)
            ->where('roles.code', RoleCode::Administrator->value)
            ->exists();

        if (! $isAdministrator) {
            return false;
        }

        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('users', 'users.id', '=', 'role_assignments.user_id')
            ->where('roles.code', RoleCode::Administrator->value)
            ->where('users.active', true)
            ->count() <= 1;
    }
}
