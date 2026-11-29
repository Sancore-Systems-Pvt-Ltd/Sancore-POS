<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Identity\Services\IdentityAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePermission
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly IdentityAudit $audit,
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $allowed = $user !== null && $this->authorization->allows($user, $permission);
        if (! $allowed) {
            if ($user !== null) {
                $this->audit->record($user->id, 'permission_denied', $user->id, [
                    'permission' => $permission,
                ]);
            }

            abort(403);
        }

        return $next($request);
    }
}
