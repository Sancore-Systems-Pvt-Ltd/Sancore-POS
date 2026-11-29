<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AuthorizationService
{
    public function hasRole(User $user, RoleCode|string $role): bool
    {
        $code = $role instanceof RoleCode ? $role->value : $role;

        return $user->active && DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $user->id)
            ->where('roles.code', $code)
            ->exists();
    }

    public function allows(
        User $user,
        PermissionCode|string $permission,
        ?int $locationId = null,
        ?int $registerId = null,
    ): bool {
        if (! $user->active) {
            return false;
        }

        if ($this->hasRole($user, RoleCode::Administrator)) {
            return true;
        }

        $code = $permission instanceof PermissionCode ? $permission->value : $permission;
        $permitted = DB::table('role_assignments')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'role_assignments.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_assignments.user_id', $user->id)
            ->where('permissions.code', $code)
            ->exists();

        if (! $permitted) {
            return false;
        }

        if ($registerId !== null) {
            $assignment = DB::table('register_staff')
                ->join('registers', 'registers.id', '=', 'register_staff.register_id')
                ->join('locations', 'locations.id', '=', 'registers.location_id')
                ->where('register_staff.user_id', $user->id)
                ->where('register_staff.register_id', $registerId)
                ->where('registers.active', true)
                ->where('locations.active', true);

            if ($locationId !== null) {
                $assignment->where('registers.location_id', $locationId);
            }

            return $assignment->exists();
        }

        if ($locationId !== null) {
            return DB::table('location_staff')
                ->join('locations', 'locations.id', '=', 'location_staff.location_id')
                ->where('location_staff.user_id', $user->id)
                ->where('location_staff.location_id', $locationId)
                ->where('locations.active', true)
                ->exists();
        }

        return true;
    }
}
