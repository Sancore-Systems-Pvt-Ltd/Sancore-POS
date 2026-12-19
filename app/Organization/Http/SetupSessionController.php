<?php

namespace App\Organization\Http;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Identity\Services\IdentityAudit;
use App\Domain\Identity\Services\SessionService;
use App\Domain\Identity\Services\TwoFactorService;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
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

        $user = $request->user();
        if ($user->two_factor_confirmed_at !== null) {
            Auth::logout();
            $request->session()->regenerate();
            $request->session()->put('two_factor_pending_user_id', $user->id);

            return redirect()->route('two-factor.challenge');
        }

        return $this->completeLogin($request, $user);
    }

    public function challenge(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('two_factor_pending_user_id')) {
            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge');
    }

    public function verifyChallenge(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $userId = $request->session()->get('two_factor_pending_user_id');
        $user = is_int($userId) ? User::query()->where('id', $userId)->where('active', true)->first() : null;
        if ($user === null || $user->two_factor_secret === null) {
            $request->session()->forget('two_factor_pending_user_id');

            return redirect()->route('login');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);
        $secret = Crypt::decryptString($user->two_factor_secret);
        $valid = $twoFactor->verifyCode($secret, $data['code']);
        if (! $valid && is_string($user->two_factor_recovery_codes)) {
            $updatedCodes = $twoFactor->consumeRecoveryCode($user->two_factor_recovery_codes, $data['code']);
            if ($updatedCodes !== null) {
                $user->forceFill(['two_factor_recovery_codes' => $updatedCodes])->save();
                $valid = true;
            }
        }
        if (! $valid) {
            $this->audit->record(null, 'two_factor_failed', $user->id, ['ip' => $request->ip()]);

            throw ValidationException::withMessages(['code' => 'The verification code is invalid.']);
        }

        $request->session()->forget('two_factor_pending_user_id');
        Auth::login($user);

        return $this->completeLogin($request, $user);
    }

    private function completeLogin(Request $request, User $user): RedirectResponse
    {
        $request->session()->regenerate();
        $this->sessions->start($user, $request);
        $this->audit->record($user->id, 'authenticated', $user->id);

        if ($this->authorization->allows($user, PermissionCode::OrganizationView)) {
            return redirect()->intended(route('home'));
        }

        if ($this->authorization->allows($user, PermissionCode::SetupSalesView)) {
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
