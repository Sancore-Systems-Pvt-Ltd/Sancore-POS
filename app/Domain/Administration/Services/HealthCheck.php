<?php

namespace App\Domain\Administration\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Synthetic availability probe (NFR-06, NFR-18). Each check reports ok, warn or fail with a short fixed message;
 * exception text is never returned because it can carry SQL, paths or connection details.
 *
 * - fail: the application cannot serve sales (database, cache/sessions or private file storage) -> HTTP 503.
 * - warn: the application serves sales but needs an administrator (queue backlog, failed jobs, stale backup,
 *   posting conflicts left unresolved).
 */
final class HealthCheck
{
    /**
     * @return array{status: string, checked_at: string, checks: array<string, array{status: string, message: string, duration_ms: float}>}
     */
    public function run(): array
    {
        $checks = [
            'database' => $this->measure('database', fn (): array => $this->database()),
            'cache' => $this->measure('cache', fn (): array => $this->cache()),
            'storage' => $this->measure('storage', fn (): array => $this->storage()),
            'queue' => $this->measure('queue', fn (): array => $this->queue()),
            'backup' => $this->measure('backup', fn (): array => $this->backup()),
            'postings' => $this->measure('postings', fn (): array => $this->postings()),
        ];
        $statuses = array_column($checks, 'status');
        $status = in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'degraded' : 'ok');

        return ['status' => $status, 'checked_at' => now()->toIso8601String(), 'checks' => $checks];
    }

    /** @return array{0: string, 1: string} */
    private function database(): array
    {
        // A real application table, not only SELECT 1, so a missing or unmigrated schema fails the check.
        DB::table('business_settings')->limit(1)->count();

        return ['ok', 'Database reachable.'];
    }

    /** @return array{0: string, 1: string} */
    private function cache(): array
    {
        $key = 'health-check:'.Str::uuid();
        Cache::put($key, 'ok', 60);
        $read = Cache::pull($key);

        return $read === 'ok' ? ['ok', 'Cache read and write succeeded.'] : ['fail', 'Cache did not return the written value.'];
    }

    /** @return array{0: string, 1: string} */
    private function storage(): array
    {
        // Attachments and exports live on the private local disk.
        $disk = Storage::disk('local');
        $path = 'health/'.Str::uuid().'.txt';
        $disk->put($path, 'ok');
        $read = $disk->get($path);
        $disk->delete($path);

        return $read === 'ok' ? ['ok', 'Private storage writable.'] : ['fail', 'Private storage did not return the written file.'];
    }

    /** @return array{0: string, 1: string} */
    private function queue(): array
    {
        $recentFailures = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $oldestWaitMinutes = null;
        if (config('queue.default') === 'database') {
            $oldest = DB::table((string) config('queue.connections.database.table', 'jobs'))->whereNull('reserved_at')->min('available_at');
            $oldestWaitMinutes = $oldest === null ? null : max(0, intdiv(now()->getTimestamp() - (int) $oldest, 60));
        }
        $maxWait = (int) config('pos.health.queue_max_wait_minutes');

        if ($oldestWaitMinutes !== null && $oldestWaitMinutes > $maxWait) {
            return ['warn', "Oldest queued job has waited {$oldestWaitMinutes} minutes; check the queue worker."];
        }
        if ($recentFailures > 0) {
            return ['warn', "{$recentFailures} background job(s) failed in the last 24 hours."];
        }

        return ['ok', 'Queue is processing and no jobs failed in the last 24 hours.'];
    }

    /**
     * NFR-18: rejected postings that nobody has resolved yet.
     *
     * @return array{0: string, 1: string}
     */
    private function postings(): array
    {
        $maxAge = (int) config('pos.health.conflict_max_age_hours');
        $stale = DB::table('posting_conflicts')->whereNull('resolved_at')->where('occurred_at', '<', now()->subHours($maxAge))->count();
        $open = DB::table('posting_conflicts')->whereNull('resolved_at')->count();

        if ($stale > 0) {
            return ['warn', "{$stale} rejected posting(s) unresolved for over {$maxAge} hours."];
        }

        return ['ok', $open === 0 ? 'No unresolved posting conflicts.' : "{$open} recent rejected posting(s) awaiting review."];
    }

    /** @return array{0: string, 1: string} */
    private function backup(): array
    {
        $directory = (string) config('pos.backup_path');
        $newest = null;
        foreach (glob(rtrim($directory, '\\/').DIRECTORY_SEPARATOR.'*.zip') ?: [] as $path) {
            $modified = @filemtime($path);
            if ($modified !== false && ($newest === null || $modified > $newest)) {
                $newest = $modified;
            }
        }
        if ($newest === null) {
            return ['warn', 'No backup archive found.'];
        }
        $ageHours = intdiv(max(0, now()->getTimestamp() - $newest), 3600);
        $maxAge = (int) config('pos.health.backup_max_age_hours');

        return $ageHours > $maxAge
            ? ['warn', "Newest backup is {$ageHours} hours old (limit {$maxAge})."]
            : ['ok', "Newest backup is {$ageHours} hours old."];
    }

    /**
     * @param  callable(): array{0: string, 1: string}  $check
     * @return array{status: string, message: string, duration_ms: float}
     */
    private function measure(string $name, callable $check): array
    {
        $started = hrtime(true);
        try {
            [$status, $message] = $check();
        } catch (Throwable $exception) {
            // Searchable operational log entry (NFR-18) without the exception message.
            Log::error('Health check failed.', ['check' => $name, 'exception_type' => $exception::class]);
            [$status, $message] = ['fail', 'Check could not complete.'];
        }

        return ['status' => $status, 'message' => $message, 'duration_ms' => round((hrtime(true) - $started) / 1e6, 1)];
    }
}
