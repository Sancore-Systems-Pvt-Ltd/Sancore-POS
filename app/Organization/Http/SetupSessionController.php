<?php

namespace App\Organization\Http;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Identity\Services\IdentityAudit;
use App\Domain\Identity\Services\SessionService;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SetupSessionController
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly SessionService $sessions,
        private readonly IdentityAudit $audit,
    ) {}

    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()?->can('manage-organization')) {
            return redirect()->route('home');
        }
        if ($request->user()?->can('post-setup-sale')) {
            return redirect()->route('setup-sales.show');
        }

        return view('organization.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! Auth::attemptWhen($credentials, fn (User $user) => $user->active)) {
            // FR-ADM-03: failed sign-ins are audited with the account identity only, never the password.
            $subject = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($credentials['email'])])->value('id');
            $this->audit->record(null, 'authentication_failed', $subject === null ? null : (int) $subject, [
                'email' => mb_strtolower($credentials['email']), 'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => 'The email or password is incorrect, or this account is inactive.',
            ]);
        }

        $request->session()->regenerate();
        $this->sessions->start($request->user(), $request);
        $this->audit->record($request->user()->id, 'authenticated', $request->user()->id);

        if ($this->authorization->allows($request->user(), PermissionCode::OrganizationView)) {
            return redirect()->intended(route('home'));
        }

        if ($this->authorization->allows($request->user(), PermissionCode::SetupSalesView)) {
            $request->session()->forget('url.intended');

            return redirect()->route('setup-sales.show');
        }

        $request->session()->forget('url.intended');

        return redirect()->route('home');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $userId = $request->user()?->id;
        $this->sessions->revokeCurrent($request, $userId);
        if ($userId !== null) {
            $this->audit->record($userId, 'signed_out', $userId);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
