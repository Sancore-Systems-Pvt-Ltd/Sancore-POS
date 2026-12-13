<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Parties\Services\PartyStatement;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PartyAgingController extends Controller
{
    public function __invoke(Request $request, string $party, PartyStatement $statements): JsonResponse
    {
        abort_unless(in_array($party, ['customer', 'supplier'], true), 404);
        $data = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'party_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $table = $party === 'customer' ? 'customers' : 'suppliers';
        $balances = [];
        $ids = DB::table($table)
            ->when(isset($data['party_id']), fn ($query) => $query->where('id', $data['party_id']))
            ->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $statement = $party === 'customer'
                ? $statements->receivable((int) $id, $data['as_of'])
                : $statements->payable((int) $id, $data['as_of']);
            $debtDirection = $party === 'customer' ? 'debit' : 'credit';
            $buckets = ['current' => 0, '1_30' => 0, '31_60' => 0, '61_plus' => 0];
            foreach ($statement['entries'] as $entry) {
                if ($entry['direction'] !== $debtDirection || $entry['outstanding_minor'] <= 0) {
                    continue;
                }
                $days = $entry['due_date'] === null ? 0 : max(0, (int) CarbonImmutable::parse($entry['due_date'])->diffInDays($data['as_of'], false));
                $bucket = $days === 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : '61_plus'));
                $buckets[$bucket] += $entry['outstanding_minor'];
            }
            if ($statement['entries'] !== []) {
                $balances[] = [
                    'party_id' => (int) $id,
                    'balance_minor' => $statement['balance_minor'],
                    'unused_credit_minor' => $statement['unused_credit_minor'],
                    'aging_minor' => $buckets,
                    'document_url' => route($party === 'customer' ? 'parties.customers.statement' : 'parties.suppliers.statement', $id),
                ];
            }
        }

        return response()->json([
            'basis' => 'ledger entries and allocations as of date',
            'party' => $party,
            'as_of' => $data['as_of'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $balances,
        ]);
    }
}
