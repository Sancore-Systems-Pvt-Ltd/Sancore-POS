<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ImportJobReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate(['kind' => ['sometimes', 'in:customer_opening_due,supplier_opening_due,opening_stock,customer_master,supplier_master,item_master']]);
        $batches = DB::table('data_import_batches')
            ->when(isset($filters['kind']), fn ($query) => $query->where('kind', $filters['kind']))
            ->orderByDesc('id')->limit(200)->get();
        $rows = DB::table('data_import_rows')->whereIn('data_import_batch_id', $batches->pluck('id'))
            ->orderBy('data_import_batch_id')->orderBy('row_number')->get()
            ->groupBy('data_import_batch_id');

        return response()->json(['basis' => 'committed import batches', 'generated_at' => now()->toIso8601String(),
            'recovery_verifications' => DB::table('data_recovery_verifications')->orderByDesc('id')->limit(50)->get(),
            'batches' => $batches->map(fn ($batch): array => [
                'id' => (int) $batch->id, 'kind' => $batch->kind, 'sha256' => $batch->sha256,
                'row_count' => (int) $batch->row_count, 'created_at' => $batch->created_at,
                'rows' => $rows->get($batch->id, collect()),
            ])]);
    }
}
