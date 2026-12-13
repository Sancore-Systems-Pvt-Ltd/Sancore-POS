<?php

namespace App\Http\Controllers\Data;

use App\Http\Controllers\Controller;
use App\Organization\SetupPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OpeningStockImportController extends Controller
{
    public function __invoke(Request $request, SetupPosting $posting): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'commit' => ['sometimes', 'boolean'],
        ]);
        $bytes = file_get_contents($data['file']->getRealPath());
        $hash = hash('sha256', $bytes);
        $lines = preg_split('/\r\n|\n|\r/', trim($bytes));
        $rows = array_map('str_getcsv', $lines);
        if (array_shift($rows) !== ['location_id', 'item_variant_id', 'quantity', 'unit_cost_minor']) {
            throw ValidationException::withMessages(['file' => 'Unexpected opening stock CSV header.']);
        }
        if (count($rows) < 1 || count($rows) > 1000) {
            throw ValidationException::withMessages(['file' => 'Provide between 1 and 1000 rows.']);
        }
        $preview = [];
        $seen = [];
        $totalQuantity = 0;
        $totalValueMinor = 0;
        $cutoff = DB::table('business_settings')->where('id', 1)->value('inventory_start_date');
        foreach ($rows as $index => $row) {
            $status = 'create';
            $reason = null;
            if (count($row) !== 4 || ! ctype_digit($row[0]) || ! ctype_digit($row[1])
                || ! ctype_digit($row[2]) || (int) $row[2] <= 0 || (int) $row[2] > 1000000
                || ! ctype_digit($row[3]) || (int) $row[3] > 1000000000
                || ! DB::table('locations')->where('id', (int) $row[0])->where('active', true)->exists()
                || ! DB::table('item_variants')->where('id', (int) $row[1])->exists()) {
                $status = 'rejected';
                $reason = 'Invalid location, variant, quantity, or unit cost.';
            } elseif (isset($seen[$row[0].':'.$row[1]])
                || DB::table('opening_stock')->where('location_id', (int) $row[0])->where('item_variant_id', (int) $row[1])->exists()
                || DB::table('stock_movements')->where('location_id', (int) $row[0])
                    ->where('item_variant_id', (int) $row[1])->whereDate('effective_date', '<=', $cutoff)->exists()) {
                $status = 'duplicate';
                $reason = 'Duplicate location/variant or existing opening/historical stock on or before cut-off date.';
            } else {
                $totalQuantity += (int) $row[2];
                $totalValueMinor += (int) $row[2] * (int) $row[3];
            }
            if (count($row) === 4) {
                $seen[$row[0].':'.$row[1]] = true;
            }
            $preview[] = [
                'row' => $index + 2,
                'status' => $status,
                'reason' => $reason,
                'valid' => $status === 'create',
                'values' => $row,
            ];
        }
        $committed = DB::table('data_import_batches')->where('sha256', $hash)->exists();
        if ($request->boolean('commit')) {
            if ($committed || collect($preview)->contains('valid', false)) {
                throw ValidationException::withMessages(['file' => 'Batch already committed or contains invalid rows.']);
            }
            DB::transaction(function () use ($hash, $rows, $request, $posting): void {
                $batchId = DB::table('data_import_batches')->insertGetId([
                    'sha256' => $hash, 'kind' => 'opening_stock', 'row_count' => count($rows),
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($rows as $index => $row) {
                    $posting->openStock($request->user(), [
                        'location_id' => (int) $row[0], 'item_variant_id' => (int) $row[1],
                        'quantity' => (int) $row[2], 'unit_cost_minor' => (int) $row[3],
                    ]);
                    DB::table('data_import_rows')->insert([
                        'data_import_batch_id' => $batchId, 'row_number' => $index + 2,
                        'status' => 'posted', 'source_key' => $row[0].':'.$row[1],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
        }

        return response()->json([
            'sha256' => $hash,
            'already_committed' => $committed,
            'committed' => $request->boolean('commit'),
            'summary' => [
                'total_rows' => count($preview),
                'creates' => collect($preview)->where('status', 'create')->count(),
                'updates' => 0,
                'duplicates' => collect($preview)->where('status', 'duplicate')->count(),
                'rejected' => collect($preview)->where('status', 'rejected')->count(),
                'reconciliation' => ['total_quantity' => $totalQuantity, 'total_value_minor' => $totalValueMinor],
            ],
            'rows' => $preview,
        ]);
    }
}
