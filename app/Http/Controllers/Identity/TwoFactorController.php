<?php

namespace App\Http\Controllers\Identity;

use App\Domain\Identity\Services\IdentityAudit;
use App\Domain\Identity\Services\TwoFactorService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class TwoFactorController extends Controller
{
    public function show(Request $request, TwoFactorService $twoFactor): View
    {
        $user = $request->user();
        $pendingSecret = $request->session()->get('two_factor_setup_secret');
        if ($user->two_factor_confirmed_at === null && ! is_string($pendingSecret)) {
            $pendingSecret = $twoFactor->generateSecret();
            $request->session()->put('two_factor_setup_secret', $pendingSecret);
        }

        return view('identity.two-factor', [
            'enabled' => $user->two_factor_confirmed_at !== null,
            'secret' => $pendingSecret,
            'uri' => is_string($pendingSecret) ? $twoFactor->provisioningUri($user->email, $pendingSecret) : null,
            'recoveryCodes' => $request->session()->pull('two_factor_recovery_codes', []),
        ]);
    }

    public function enable(Request $request, TwoFactorService $twoFactor, IdentityAudit $audit): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $secret = $request->session()->get('two_factor_setup_secret');
        if (! is_string($secret) || ! $twoFactor->verifyCode($secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'The verification code is invalid.']);
        }
        $codes = $twoFactor->generateRecoveryCodes();
        $request->user()->forceFill([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes),
        ])->save();
        $request->session()->forget('two_factor_setup_secret');
        $request->session()->put('two_factor_recovery_codes', $codes);
        $audit->record($request->user()->id, 'two_factor_enabled', $request->user()->id);

        return redirect()->route('identity.two-factor.show')->with('status', 'Two-factor authentication enabled.');
    }

    public function destroy(Request $request, IdentityAudit $audit): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }
        $request->user()->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
        ])->save();
        $audit->record($request->user()->id, 'two_factor_disabled', $request->user()->id);

        return redirect()->route('identity.two-factor.show')->with('status', 'Two-factor authentication disabled.');
    }
}
