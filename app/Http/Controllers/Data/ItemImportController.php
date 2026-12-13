<?php

namespace App\Http\Controllers\Data;

use App\Domain\Catalogue\Actions\CatalogueWriter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ItemImportController extends Controller
{
    public function __invoke(Request $request, CatalogueWriter $writer): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'], 'commit' => ['sometimes', 'boolean']]);
        $bytes = file_get_contents($data['file']->getRealPath());
        $hash = hash('sha256', $bytes);
        $rows = array_map('str_getcsv', preg_split('/\r\n|\n|\r/', trim($bytes)));
        if (array_shift($rows) !== ['sku', 'name', 'type', 'category_id', 'unit_id', 'sales_price_minor', 'purchase_price_minor', 'tracking_mode']) {
            throw ValidationException::withMessages(['file' => 'Unexpected item CSV header.']);
        }
        if (count($rows) < 1 || count($rows) > 1000) {
            throw ValidationException::withMessages(['file' => 'Provide between 1 and 1000 rows.']);
        }
        $seen = [];
        $preview = [];
        $goodsCount = 0;
        $serviceCount = 0;
        foreach ($rows as $index => $row) {
            $sku = strtoupper($row[0] ?? '');
            $status = 'create';
            $reason = null;
            if (count($row) !== 8 || ! preg_match('/^[A-Z0-9._-]{1,64}$/', $sku)
                || trim($row[1]) === '' || mb_strlen($row[1]) > 160
                || ! in_array($row[2], ['goods', 'service'], true)
                || ! ctype_digit($row[3]) || ! ctype_digit($row[4])
                || ! ctype_digit($row[5]) || (int) $row[5] > 1000000000000
                || ! ctype_digit($row[6]) || (int) $row[6] > 1000000000000
                || ! in_array($row[7], ['untracked', 'quantity', 'serialized'], true)
                || ($row[2] === 'service' && $row[7] !== 'untracked')
                || ! DB::table('categories')->where('id', (int) $row[3])->where('active', true)->exists()
                || ! DB::table('units')->where('id', (int) $row[4])->where('active', true)->exists()) {
                $status = 'rejected';
                $reason = 'Invalid item fields, category, unit, price, or tracking mode.';
            } elseif (isset($seen[$sku]) || DB::table('item_variants')->where('sku', $sku)->exists()) {
                $status = 'duplicate';
                $reason = 'Duplicate SKU in file or existing catalogue.';
            } else {
                $row[2] === 'goods' ? $goodsCount++ : $serviceCount++;
            }
            if ($sku !== '') {
                $seen[$sku] = true;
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
            DB::transaction(function () use ($request, $writer, $rows, $hash): void {
                $batch = DB::table('data_import_batches')->insertGetId([
                    'sha256' => $hash, 'kind' => 'item_master', 'row_count' => count($rows),
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($rows as $index => $row) {
                    $writer->createItem($request->user(), [
                        'type' => $row[2], 'name' => $row[1], 'category_id' => (int) $row[3],
                        'unit_id' => (int) $row[4], 'active' => true,
                        'defaults' => ['sales_price_minor' => (int) $row[5], 'purchase_price_minor' => (int) $row[6],
                            'tracking_mode' => $row[7], 'returnable' => true],
                        'attributes' => [], 'variants' => [['sku' => strtoupper($row[0]), 'attributes' => []]],
                    ]);
                    DB::table('data_import_rows')->insert([
                        'data_import_batch_id' => $batch, 'row_number' => $index + 2, 'status' => 'posted',
                        'source_key' => strtoupper($row[0]), 'created_at' => now(), 'updated_at' => now(),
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
                'reconciliation' => ['goods_count' => $goodsCount, 'service_count' => $serviceCount],
            ],
            'rows' => $preview,
        ]);
    }
}
