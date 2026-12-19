<?php

namespace App\Http\Controllers\Data;

use App\Domain\Parties\Actions\PartyWriter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PartyImportController extends Controller
{
    public function __invoke(Request $request, PartyWriter $writer): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'party' => ['required', 'in:customer,supplier'], 'commit' => ['sometimes', 'boolean'],
        ]);
        $party = $data['party'];
        $bytes = file_get_contents($data['file']->getRealPath());
        $hash = hash('sha256', $bytes);
        $rows = array_map('str_getcsv', preg_split('/\r\n|\n|\r/', trim($bytes)));
        if (array_shift($rows) !== ['account_number', 'display_name', 'type']) {
            throw ValidationException::withMessages(['file' => 'Expected account_number,display_name,type header.']);
        }
        if (count($rows) < 1 || count($rows) > 1000) {
            throw ValidationException::withMessages(['file' => 'Provide between 1 and 1000 rows.']);
        }
        $seen = [];
        $preview = [];
        foreach ($rows as $index => $row) {
            $key = $row[0] ?? '';
            $status = 'create';
            $reason = null;
            if (count($row) !== 3
                || ! preg_match($party === 'supplier' ? '/^[A-Za-z0-9_-]{1,32}$/' : '/^[A-Za-z0-9_-]{1,40}$/', $key)
                || trim($row[1]) === '' || mb_strlen($row[1]) > 160
                || ! in_array($row[2], ['individual', 'business'], true)) {
                $status = 'rejected';
                $reason = 'Invalid account code, display name, or party type.';
            } elseif (isset($seen[$key])
                || DB::table('parties')->where('normalized_name', mb_strtolower(trim($row[1])))->exists()
                || DB::table($party === 'customer' ? 'customers' : 'suppliers')
                    ->where($party === 'customer' ? 'account_number' : 'code', $key)->exists()) {
                $status = 'duplicate';
                $reason = 'Duplicate account code or display name in file or existing records.';
            }
            if ($key !== '') {
                $seen[$key] = true;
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
            DB::transaction(function () use ($request, $writer, $party, $hash, $rows): void {
                $batch = DB::table('data_import_batches')->insertGetId([
                    'sha256' => $hash, 'kind' => $party.'_master', 'row_count' => count($rows),
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($rows as $index => $row) {
                    $partyId = $writer->create($request->user(), [
                        'type' => $row[2], 'display_name' => $row[1],
                    ]);
                    if ($party === 'customer') {
                        $writer->addCustomer($request->user(), $partyId, ['account_number' => $row[0], 'terms_days' => 0]);
                    } else {
                        $writer->addSupplier($request->user(), $partyId, ['code' => $row[0], 'payment_terms_days' => 0]);
                    }
                    DB::table('data_import_rows')->insert([
                        'data_import_batch_id' => $batch, 'row_number' => $index + 2, 'status' => 'posted',
                        'source_key' => $row[0], 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
        }

        $creates = collect($preview)->where('status', 'create')->count();

        return response()->json([
            'sha256' => $hash,
            'already_committed' => $committed,
            'committed' => $request->boolean('commit'),
            'summary' => [
                'total_rows' => count($preview),
                'creates' => $creates,
                'updates' => 0,
                'duplicates' => collect($preview)->where('status', 'duplicate')->count(),
                'rejected' => collect($preview)->where('status', 'rejected')->count(),
                'reconciliation' => [$party.'_count' => $creates],
            ],
            'rows' => $preview,
        ]);
    }
}
