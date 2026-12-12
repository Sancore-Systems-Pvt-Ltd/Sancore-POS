<?php

use App\Http\Middleware\EnsureActiveIdentity;
use App\Http\Middleware\EnsureValidAuthSession;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\ReportMetadata;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [ReportMetadata::class]);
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
