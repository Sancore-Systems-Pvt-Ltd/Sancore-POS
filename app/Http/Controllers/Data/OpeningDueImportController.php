<?php

namespace App\Http\Controllers\Data;

use App\Domain\Parties\Services\AccountLedger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OpeningDueImportController extends Controller
{
    public function __invoke(Request $request, AccountLedger $ledger): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'commit' => ['sometimes', 'boolean'],
            'party' => ['required', 'in:customer,supplier'],
        ]);
        $party = $data['party'];
        $bytes = file_get_contents($data['file']->getRealPath());
        $hash = hash('sha256', $bytes);
        $lines = preg_split('/\r\n|\n|\r/', trim($bytes));
        $rows = array_map('str_getcsv', $lines);
        if (array_shift($rows) !== [$party.'_id', 'amount_minor', 'effective_date', 'currency']) {
            throw ValidationException::withMessages(['file' => 'Unexpected opening dues CSV header.']);
        }
        if (count($rows) > 1000 || $rows === []) {
            throw ValidationException::withMessages(['file' => 'Provide between 1 and 1000 rows.']);
        }
        $preview = [];
        $seenParties = [];
        $totalAmountMinor = 0;
        foreach ($rows as $index => $row) {
            $status = 'create';
            $reason = null;
            if (count($row) !== 4 || ! ctype_digit($row[0]) || ! ctype_digit($row[1])
                || (int) $row[1] <= 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $row[2])
                || ! checkdate((int) substr($row[2], 5, 2), (int) substr($row[2], 8, 2), (int) substr($row[2], 0, 4))
                || ! in_array($row[3], ['LKR'], true)
                || ! DB::table($party === 'customer' ? 'customers' : 'suppliers')->where('id', (int) $row[0])->exists()) {
                $status = 'rejected';
                $reason = 'Invalid party ID, amount, effective date, or currency.';
            } elseif (isset($seenParties[$row[0]])
                || DB::table($party === 'customer' ? 'customer_receivable_entries' : 'supplier_payable_entries')
                    ->where($party.'_id', (int) $row[0])
                    ->whereDate('effective_date', '<=', $row[2])->exists()) {
                $status = 'duplicate';
                $reason = 'Duplicate party in file or existing ledger history on or before cut-off date.';
            } else {
                $totalAmountMinor += (int) $row[1];
            }
            if (count($row) === 4) {
                $seenParties[$row[0]] = true;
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
            DB::transaction(function () use ($hash, $rows, $request, $ledger, $party): void {
                $batchId = DB::table('data_import_batches')->insertGetId([
                    'sha256' => $hash, 'kind' => $party.'_opening_due', 'row_count' => count($rows),
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($rows as $index => $row) {
                    $entry = [
                        'kind' => 'opening', 'direction' => $party === 'customer' ? 'debit' : 'credit',
                        'document_number' => 'IMP-'.substr($hash, 0, 32).'-'.($index + 1),
                        'source_type' => null, 'source_id' => null,
                        'amount_minor' => (int) $row[1], 'effective_date' => $row[2], 'currency' => $row[3],
                    ];
                    if ($party === 'customer') {
                        $ledger->recordReceivable($request->user(), (int) $row[0], $entry);
                    } else {
                        $ledger->recordPayable($request->user(), (int) $row[0], $entry);
                    }
                    DB::table('data_import_rows')->insert([
                        'data_import_batch_id' => $batchId, 'row_number' => $index + 2,
                        'status' => 'posted', 'source_key' => $party.':'.$row[0],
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
                'reconciliation' => ['total_amount_minor' => $totalAmountMinor],
            ],
            'rows' => $preview,
        ]);
    }
}
