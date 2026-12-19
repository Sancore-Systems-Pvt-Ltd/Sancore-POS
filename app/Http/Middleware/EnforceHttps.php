<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NFR-09: when HTTPS is enforced (POS_FORCE_HTTPS, on by default in production) plain-HTTP requests are redirected to
 * HTTPS, or refused for non-GET requests so a form post never travels in clear text, and HTTPS responses carry HSTS.
 * Laravel's /up liveness probe is left alone for load balancers that probe over internal HTTP.
 */
final class EnforceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('pos.force_https') || $request->is('up')) {
            return $next($request);
        }

        if (! $request->secure()) {
            if (! $request->isMethodSafe()) {
                abort(403, 'Use HTTPS.');
            }

            return redirect()->secure($request->getRequestUri(), 301);
        }

        $response = $next($request);
        $response->headers->set('Strict-Transport-Security', 'max-age='.(int) config('pos.hsts_max_age').'; includeSubDomains');

        return $response;
    }
}
