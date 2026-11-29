<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\IdentityAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class AssignRole
{
    public function __construct(private readonly IdentityAudit $audit) {}

    public function handle(User $actor, int $userId, string $roleCode, bool $enabled): void
    {
        DB::transaction(function () use ($actor, $userId, $roleCode, $enabled): void {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $role = DB::table('roles')->where('code', $roleCode)->lockForUpdate()->first();
            abort_if($role === null, 404);

            if ($enabled && ! $user->active) {
                throw new BusinessRuleException('Activate this account before assigning a role.');
            }

            $assignment = DB::table('role_assignments')->where([
                'user_id' => $user->id,
                'role_id' => $role->id,
            ]);

            if ($enabled) {
                if (! $assignment->exists()) {
                    $assignment->insert([
                        'user_id' => $user->id,
                        'role_id' => $role->id,
                        'assigned_by' => $actor->id,
                        'assigned_at' => now(),
                    ]);
                }
            } else {
                if ($roleCode === RoleCode::Administrator->value && $this->isFinalAdministrator($user->id)) {
                    throw new BusinessRuleException('The final active administrator must retain that role.');
                }

                $assignment->delete();
            }

            $this->audit->record(
                $actor->id,
                $enabled ? 'role_assigned' : 'role_revoked',
                $user->id,
                ['role' => $roleCode],
            );
        }, 3);
    }

    private function isFinalAdministrator(int $userId): bool
    {
        $hasRole = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->where('roles.code', RoleCode::Administrator->value)
            ->exists();

        return $hasRole && DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('users', 'users.id', '=', 'role_assignments.user_id')
            ->where('roles.code', RoleCode::Administrator->value)
            ->where('users.active', true)
            ->count() <= 1;
    }
}
