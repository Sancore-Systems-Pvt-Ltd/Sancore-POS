<?php

namespace App\Http\Controllers\Administration;

use App\Domain\Administration\Services\HealthCheck;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated synthetic check for hosted availability monitoring (NFR-06). The monitor sends
 * "Authorization: Bearer <POS_HEALTH_TOKEN>". With no token configured the endpoint does not exist (404), so an
 * unconfigured install exposes nothing. 200 = ok or degraded (still serving sales), 503 = fail.
 */
final class HealthController extends Controller
{
    public function __invoke(Request $request, HealthCheck $health): JsonResponse
    {
        $token = (string) config('pos.health.token');
        abort_if($token === '', 404);
        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Unauthenticated.'], 401)->header('Cache-Control', 'no-store');
        }

        $result = $health->run();

        return response()->json($result, $result['status'] === 'fail' ? 503 : 200)->header('Cache-Control', 'no-store');
    }
}
