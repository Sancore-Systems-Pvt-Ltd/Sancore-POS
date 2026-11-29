<?php

namespace App\Organization\Http;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Models\User;
use App\Organization\SetupAudit;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class StaffAssignmentController
{
    public function update(
        StaffAssignmentRequest $request,
        AuthorizationService $authorization,
    ): RedirectResponse {
        $data = $request->validated();
        $actorId = $request->user()->id;
        $remove = $request->isMethod('DELETE');
        $register = isset($data['register_id']) ? DB::table('registers')->find($data['register_id']) : null;
        $locationId = $register?->location_id ?? $data['location_id'];
        abort_unless(
            $authorization->allows(
                $request->user(),
                PermissionCode::ScopesAssign,
                (int) $locationId,
                $register?->id,
            ),
            403,
        );

        DB::transaction(function () use ($data, $actorId, $remove) {
            // Serialize assignment changes for the same staff member.
            $user = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            $register = isset($data['register_id'])
                ? DB::table('registers')->where('id', $data['register_id'])->lockForUpdate()->first()
                : null;
            abort_if(isset($data['register_id']) && $register === null, 404);

            $locationId = $register->location_id ?? $data['location_id'];
            $locationKey = ['user_id' => $user->id, 'location_id' => $locationId];
            $locationAssignment = DB::table('location_staff')->where($locationKey);
            $key = $register ? $locationKey + ['register_id' => $register->id] : $locationKey;
            $assignment = $register ? DB::table('register_staff')->where($key) : $locationAssignment;

            if ($remove) {
                if ($assignment->delete() === 0) {
                    return;
                }
            } else {
                if ($register && ! $locationAssignment->exists()) {
                    throw new BusinessRuleException('Assign this staff member to the register’s location first.');
                }

                if ($assignment->exists()) {
                    return;
                }

                $assignment->insert($key);
            }

            DB::table('staff_assignment_events')->insert($key + [
                'actor_id' => $actorId,
                'action' => $remove ? 'removed' : 'assigned',
                'created_at' => now(),
            ]);
            SetupAudit::record($actorId, $remove ? 'removed' : 'assigned', 'staff_assignment', $user->id, [
                'location_id' => $locationId,
                'register_id' => $register?->id,
            ]);
        }, 3);

        return redirect()->route('organization.show', [], 303)
            ->withFragment('staff-assignments')
            ->with('status', $remove ? 'Staff assignment removed.' : 'Staff assignment saved.');
    }
}
