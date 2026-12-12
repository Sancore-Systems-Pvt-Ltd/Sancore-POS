<?php

namespace App\Http\Controllers\Administration;

use App\Domain\Administration\Services\NotificationCenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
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
}
