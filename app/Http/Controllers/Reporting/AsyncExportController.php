<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AsyncExportController extends Controller
{
    public function show(Request $request, string $export): JsonResponse
    {
        $row = $this->owned($request, $export);

        return response()->json([
            'id' => $row->id,
            'status' => $row->status,
            'download_url' => $row->status === 'ready' ? route('exports.download', $row->id) : null,
            'error' => $row->error,
        ]);
    }

    public function download(Request $request, string $export): BinaryFileResponse
    {
        $row = $this->owned($request, $export);
        abort_unless($row->status === 'ready' && $row->path && Storage::disk('local')->exists($row->path), 404);

        return response()->download(Storage::disk('local')->path($row->path), $row->name.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function owned(Request $request, string $id): object
    {
        $row = DB::table('async_exports')->where('id', $id)->where('user_id', $request->user()->id)->first();
        abort_if($row === null, 404);
        $permission = $row->kind === 'report' ? 'reports.export' : 'protected_data.export';
        abort_unless(app(AuthorizationService::class)->allows($request->user(), $permission), 403);

        return $row;
    }
}
