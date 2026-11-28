<?php

namespace App\Organization\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SetupSessionController
{
    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()?->can('manage-organization')) {
            return redirect()->route('organization.show');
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

        if (! Auth::attemptWhen($credentials, fn (User $user) => $user->can('post-setup-sale'))) {
            throw ValidationException::withMessages([
                'email' => 'The email or password is incorrect, or this account cannot access setup.',
            ]);
        }

        $request->session()->regenerate();

        if (! $request->user()->can('manage-organization')) {
            $request->session()->forget('url.intended');

            return redirect()->route('setup-sales.show');
        }

        return redirect()->intended(route('organization.show'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
