<?php

namespace App\Http\Controllers\Administration;

use App\Domain\Audit\Services\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Read-only audit history across every module (FR-ADM-03, FR-ADM-04, NFR-20). There are no write actions here. */
final class AuditController extends Controller
{
    public function index(Request $request, AuditLog $log): View|JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'module' => ['nullable', 'string', 'max:16'], 'action' => ['nullable', 'string', 'max:80'],
            'actor_id' => ['nullable', 'integer'], 'subject_type' => ['nullable', 'string', 'max:50'],
            'subject_id' => ['nullable', 'integer'], 'search' => ['nullable', 'string', 'max:100'],
        ]);
        $events = $log->search($filters);
        if ($request->expectsJson()) {
            return response()->json(['data' => $events->items(), 'meta' => ['total' => $events->total()]]);
        }

        return view('administration.audit.index', [
            'events' => $events, 'filters' => $filters, 'modules' => AuditLog::MODULES, 'actions' => $log->actions(),
            'actors' => DB::table('users')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(string $source, int $event, AuditLog $log): View
    {
        $record = $log->find($source, $event);
        abort_if($record === null, 404);

        return view('administration.audit.show', ['event' => $record, 'related' => $log->related($record)]);
    }
}
