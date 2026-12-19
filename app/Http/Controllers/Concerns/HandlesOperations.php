<?php

namespace App\Http\Controllers\Concerns;

use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Support\Money;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lets one controller action serve both the JSON API (used by the POS and automated tests)
 * and ordinary HTML form submissions from the management screens.
 *
 * JSON callers keep the global 409 business-rule response. Form callers are redirected back
 * with their input preserved and the business rule shown as a readable form error.
 */
trait HandlesOperations
{
    /**
     * @param  Closure(): mixed  $action
     * @param  Closure(mixed): array|null  $json  Maps the action result to the JSON "data" payload.
     * @param  Closure(mixed): string|string|null  $redirect  Target URL after a successful form post.
     */
    protected function operate(
        Request $request,
        Closure $action,
        string $message,
        ?Closure $json = null,
        Closure|string|null $redirect = null,
        int $status = 200,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            $result = $action();
            $payload = ['message' => $message];
            if ($json !== null) {
                $payload['data'] = $json($result);
            }

            return response()->json($payload, $status);
        }

        try {
            $result = $action();
        } catch (BusinessRuleException $exception) {
            return back()->withInput()->withErrors(['business' => $exception->getMessage()]);
        }
        $target = $redirect instanceof Closure ? $redirect($result) : $redirect;

        return ($target === null ? back() : redirect($target))->with('status', $message);
    }

    /**
     * Converts operator-entered major-unit amounts into the *_minor fields the services expect.
     * An invalid amount is converted to a non-integer marker so normal validation reports it.
     *
     * @param  array<string, string>  $map  major field => minor field
     */
    protected function mergeMinorAmounts(Request $request, array $map): void
    {
        $merge = [];
        foreach ($map as $major => $minor) {
            if ($request->has($minor) || ! $request->filled($major)) {
                continue;
            }
            $merge[$minor] = Money::parse($request->input($major)) ?? 'invalid amount';
        }
        if ($merge !== []) {
            $request->merge($merge);
        }
    }
}
