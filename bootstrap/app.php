<?php

use App\Http\Controllers\Administration\HealthController;
use App\Http\Middleware\EnforceHttps;
use App\Http\Middleware\EnsureActiveIdentity;
use App\Http\Middleware\EnsureValidAuthSession;
use App\Http\Middleware\RecordPostingConflicts;
use App\Http\Middleware\ReportMetadata;
use App\Http\Middleware\RequirePermission;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Authenticated availability check for hosted monitoring (NFR-06). Registered outside the web group so a
        // monitor polling every minute creates no session or cookies.
        then: function (): void {
            Route::middleware('throttle:60,1')->get('/health', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, after TrustProxies (so X-Forwarded-Proto from a trusted proxy counts) and before the route's session
        // middleware, so a plain-HTTP request never reaches a session or a controller (NFR-09).
        $middleware->append(EnforceHttps::class);
        $middleware->web(append: [ReportMetadata::class, RecordPostingConflicts::class]);
        $middleware->alias([
            'identity.active' => EnsureActiveIdentity::class,
            'identity.session' => EnsureValidAuthSession::class,
            'permission' => RequirePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(BusinessRuleException::class);

        // Database exceptions can include SQL values and connection details in their messages.
        $exceptions->report(function (PDOException $exception): void {
            Log::error('Database operation failed.', [
                'exception_type' => $exception::class,
                'sqlstate' => $exception->errorInfo[0] ?? null,
            ]);
        })->stop();

        $exceptions->render(function (BusinessRuleException $exception, Request $request) {
            $message = $exception->getMessage() ?: 'This operation conflicts with a business rule.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'code' => $exception->ruleCode], 409);
            }

            return response()->view('errors.business-rule', ['message' => $message], 409);
        });
    })->create();
