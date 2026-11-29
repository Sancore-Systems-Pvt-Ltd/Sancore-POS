<?php

namespace App\Http\Controllers\Identity;

use App\Domain\Identity\Actions\AssignRole;
use App\Domain\Identity\Actions\ChangeUserStatus;
use App\Domain\Identity\Actions\CreateStaffUser;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Models\AuthSession;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Identity\Services\IdentityAudit;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class IdentityController
{
    public function index(Request $request, AuthorizationService $authorization): View
    {
        return view('identity.index', [
            'users' => User::query()->with('roles')->orderBy('name')->get(),
            'roles' => DB::table('roles')->orderBy('name')->get(),
            'sessions' => AuthSession::query()
                ->with('user:id,name,email')
                ->whereNull('revoked_at')->where('expires_at', '>', now())
                ->latest('last_activity_at')->get(),
            'auditEvents' => DB::table('identity_audit_events')->latest('id')->limit(50)->get(),
            'canCreate' => $authorization->allows($request->user(), PermissionCode::UsersCreate),
            'canEditStatus' => $authorization->allows($request->user(), PermissionCode::UsersDeactivate),
            'canAssignRoles' => $authorization->allows($request->user(), PermissionCode::RolesAssign),
            'canRevokeSessions' => $authorization->allows($request->user(), PermissionCode::SessionsRevoke),
            'canViewAudit' => $authorization->allows($request->user(), PermissionCode::AuditView),
        ]);
    }

    public function store(Request $request, CreateStaffUser $create): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ]);

        $create->handle($request->user()->id, $data);

        return back()->with('status', 'Staff account created. A password setup link was requested.');
    }

    public function status(Request $request, int $user, ChangeUserStatus $changeStatus): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $permission = $request->boolean('active')
            ? PermissionCode::UsersActivate
            : PermissionCode::UsersDeactivate;
        abort_unless($request->user()->can($permission->value), 403);

        $changeStatus->handle($request->user(), $user, $request->boolean('active'));

        return back()->with('status', 'Staff account status updated.');
    }

    public function role(Request $request, AssignRole $assignRole): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['required', 'string', Rule::exists('roles', 'code')],
            'enabled' => ['required', 'boolean'],
        ]);

        $assignRole->handle(
            $request->user(),
            (int) $data['user_id'],
            $data['role'],
            $request->boolean('enabled'),
        );

        return back()->with('status', 'Role assignment updated.');
    }

    public function revokeSession(
        Request $request,
        string $session,
        IdentityAudit $audit,
    ): RedirectResponse {
        $record = AuthSession::query()->whereNull('revoked_at')->findOrFail($session);
        $record->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id])->save();
        $audit->record($request->user()->id, 'session_revoked', $record->user_id);

        return back()->with('status', 'Session revoked.');
    }
}
