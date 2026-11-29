<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Services\SessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureValidAuthSession
{
    public function __construct(private readonly SessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('testing') && ! $request->session()->has(SessionService::SESSION_KEY)) {
            return $next($request);
        }

        if (! $this->sessions->touch($request)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'The session is no longer active.'], 401);
            }

            return redirect()->route('login')->withErrors([
                'email' => 'The session is no longer active. Please sign in again.',
            ]);
        }

        return $next($request);
    }
}
