<?php

namespace App\Http\Middleware;

use App\Shared\Exceptions\BusinessRuleException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * NFR-18: records a write request that was rejected by a posting conflict, so it reaches administrators instead of
 * living only on the cashier's screen. Posting is atomic, so the rejected request left nothing behind; the record is
 * what lets someone check and resolve it. Ordinary data-entry rule violations are not recorded.
 *
 * Conflicts: a business rule listed in pos.posting_conflicts (by category), or a database deadlock / lock wait timeout.
 */
final class RecordPostingConflicts
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethodSafe()) {
            return $response;
        }
        $exception = $response->exception ?? null;
        if (! $exception instanceof Throwable) {
            return $response;
        }

        $conflict = $this->classify($exception);
        if ($conflict !== null) {
            $this->record($request, ...$conflict);
        }

        return $response;
    }

    /** @return array{0: string, 1: string, 2: string}|null rule code, category, message */
    private function classify(Throwable $exception): ?array
    {
        if ($exception instanceof BusinessRuleException) {
            foreach ((array) config('pos.posting_conflicts') as $category => $codes) {
                if (in_array($exception->ruleCode, (array) $codes, true)) {
                    return [$exception->ruleCode, (string) $category, $exception->getMessage()];
                }
            }

            return null;
        }

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PDOException) {
                $driverCode = (int) ($current->errorInfo[1] ?? 0);
                $sqlState = (string) ($current->errorInfo[0] ?? $current->getCode());
                // 1213 deadlock, 1205 lock wait timeout (MariaDB/MySQL); 40001 serialization failure.
                if (in_array($driverCode, [1205, 1213], true) || $sqlState === '40001') {
                    // A fixed message: driver messages can contain SQL and values.
                    return ['database_lock_conflict', 'database', 'The posting was rejected by a database lock conflict after retries.'];
                }

                return null;
            }
        }

        return null;
    }

    private function record(Request $request, string $ruleCode, string $category, string $message): void
    {
        try {
            $key = $request->input('request_key') ?? $request->input('posting_key');
            DB::table('posting_conflicts')->insert([
                'rule_code' => Str::limit($ruleCode, 80, ''),
                'category' => $category,
                'method' => $request->method(),
                'route_name' => $request->route()?->getName(),
                'path' => Str::limit('/'.ltrim($request->path(), '/'), 255, ''),
                'actor_id' => $request->user()?->id,
                'request_key' => is_string($key) ? Str::limit($key, 100, '') : null,
                'message' => Str::limit($message, 500, ''),
                'occurred_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // Recording must never change the response the user already got.
            Log::error('Could not record posting conflict.', ['rule_code' => $ruleCode, 'exception_type' => $exception::class]);
        }
    }
}
