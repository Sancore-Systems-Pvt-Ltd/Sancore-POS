<?php

namespace App\Http\Controllers\Administration;

use App\Domain\Administration\Services\NotificationCenter;
use App\Http\Controllers\Controller;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** FR-ADM-06: notifications that link to their source record. */
final class NotificationController extends Controller
{
    public function index(Request $request, NotificationCenter $center): View|JsonResponse
    {
        $notifications = $center->for($request->user());
        if ($request->expectsJson()) {
            return response()->json(['data' => $notifications]);
        }

        return view('administration.notifications.index', [
            'groups' => $notifications->groupBy('kind'),
            'total' => $notifications->count(),
        ]);
    }

    public function failedJob(string $uuid): View
    {
        $job = DB::table('failed_jobs')->where('uuid', $uuid)->first();
        abort_if($job === null, 404);
        $payload = json_decode((string) $job->payload, true) ?: [];

        return view('administration.notifications.failed-job', [
            'job' => $job, 'name' => $payload['displayName'] ?? 'Unknown job', 'attempts' => $payload['attempts'] ?? null,
        ]);
    }

    /** NFR-18: one rejected posting, with its resolution once recorded. */
    public function postingConflict(int $conflict): View
    {
        $record = DB::table('posting_conflicts as conflict')
            ->leftJoin('users as actor', 'actor.id', '=', 'conflict.actor_id')
            ->leftJoin('users as resolver', 'resolver.id', '=', 'conflict.resolved_by')
            ->where('conflict.id', $conflict)
            ->first(['conflict.*', 'actor.name as actor_name', 'resolver.name as resolver_name']);
        abort_if($record === null, 404);

        return view('administration.notifications.posting-conflict', ['conflict' => $record]);
    }

    /** Records how a rejected posting was resolved (re-entered, corrected, or confirmed as not needed). Once only. */
    public function resolvePostingConflict(Request $request, int $conflict, OperationsAudit $audit): RedirectResponse
    {
        $data = $request->validate(['resolution_note' => ['required', 'string', 'min:5', 'max:2000']]);

        DB::transaction(function () use ($request, $conflict, $data, $audit): void {
            $record = DB::table('posting_conflicts')->where('id', $conflict)->lockForUpdate()->first();
            abort_if($record === null, 404);
            if ($record->resolved_at !== null) {
                throw new BusinessRuleException('This posting conflict was already resolved.', 'posting_conflict_resolved');
            }
            DB::table('posting_conflicts')->where('id', $conflict)->update([
                'resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolution_note' => trim($data['resolution_note']),
            ]);
            $audit->record($request->user()->id, 'ADM', 'posting_conflict_resolved', 'posting_conflict', $conflict, [
                'rule_code' => $record->rule_code, 'reason' => trim($data['resolution_note']),
            ]);
        });

        return redirect()->route('notifications.posting-conflicts.show', $conflict)->with('status', 'Resolution recorded.');
    }
}
