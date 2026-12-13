<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class ReportViewController extends Controller
{
    private const SUPPLIER_REPORTS = [
        'purchase-orders',
        'purchase-analysis',
        'supplier-bills',
        'supplier-aging',
        'supplier-payments',
    ];

    public function __invoke(Request $request, string $report, AuthorizationService $authorization): View
    {
        $definition = ReportRegistry::resolve($report, $request->user());
        $from = (string) ($request->query('from') ?: now()->startOfMonth()->toDateString());
        $to = (string) ($request->query('to') ?: now()->toDateString());
        $asOf = (string) ($request->query('as_of') ?: $to);

        $query = array_filter($request->query(), fn ($value): bool => $value !== null && $value !== '');
        if ($definition['mode'] === 'range') {
            $query['from'] ??= $from;
            $query['to'] ??= $to;
        } elseif ($definition['mode'] === 'as_of') {
            $query['as_of'] ??= $asOf;
        }

        $subRequest = Request::create($request->path(), 'GET', $query);
        $subRequest->setUserResolver(fn () => $request->user());
        $payload = ReportRegistry::execute($report, $subRequest);

        $rows = ReportRegistry::extractRows($payload);
        $columns = $rows === [] ? [] : array_keys($rows[0]);
        $currency = $payload['currency'] ?? ReportRegistry::currency();
        $cutoff = $payload['as_of'] ?? $payload['to'] ?? now()->toDateString();
        $generatedAt = $payload['generated_at'] ?? now()->toIso8601String();

        $excludedSummaryKeys = [
            'rows', 'batches', 'basis', 'from', 'to', 'as_of', 'generated_at', 'currency',
            'filters', 'cutoff', 'location_ids', 'provisional', 'revaluation_required',
            'by_tender', 'recovery_verifications', 'party', 'condition',
        ];
        $summary = collect($payload)
            ->except($excludedSummaryKeys)
            ->filter(fn ($value): bool => is_int($value) || is_float($value) || is_string($value))
            ->all();

        $hasProvisional = (bool) ($payload['provisional'] ?? false)
            || collect($rows)->contains(fn (array $row): bool => (bool) ($row['provisional'] ?? $row['provisional_cost'] ?? false));
        $unfulfilledCount = (int) ($payload['unfulfilled_count']
            ?? collect($rows)->where('unfulfilled', true)->count());
        $revaluationRequired = (bool) ($payload['revaluation_required']
            ?? DB::table('reporting_periods')->where('revaluation_required', true)->exists());

        $locationIds = ReportRegistry::authorizedLocationIds($request->user(), $authorization);
        $locations = DB::table('locations')->whereIn('id', $locationIds)->orderBy('name')->get(['id', 'name']);
        $variants = in_array('item_variant_id', $definition['filters'], true)
            ? DB::table('item_variants as v')
                ->join('items as i', 'i.id', '=', 'v.item_id')
                ->where('v.active', true)
                ->orderBy('v.sku')
                ->get(['v.id', 'v.sku', 'i.name'])
            : collect();
        $parties = in_array('party_id', $definition['filters'], true)
            ? (in_array($report, self::SUPPLIER_REPORTS, true)
                ? DB::table('suppliers as s')->join('parties as p', 'p.id', '=', 's.party_id')->orderBy('p.display_name')->get(['s.id', 'p.display_name'])
                : DB::table('customers as c')->join('parties as p', 'p.id', '=', 'c.party_id')->orderBy('p.display_name')->get(['c.id', 'p.display_name']))
            : collect();
        $registers = in_array('register_id', $definition['filters'], true)
            ? DB::table('registers')->whereIn('location_id', $locationIds)->orderBy('name')->get(['id', 'name'])
            : collect();
        $operators = in_array('operator_id', $definition['filters'], true)
            ? DB::table('users')->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('reporting.show', [
            'report' => $report,
            'definition' => $definition,
            'payload' => $payload,
            'rows' => $rows,
            'columns' => $columns,
            'summary' => $summary,
            'currency' => $currency,
            'cutoff' => $cutoff,
            'generatedAt' => $generatedAt,
            'from' => $query['from'] ?? $from,
            'to' => $query['to'] ?? $to,
            'asOf' => $query['as_of'] ?? $asOf,
            'activeFilters' => $query,
            'hasProvisional' => $hasProvisional,
            'unfulfilledCount' => $unfulfilledCount,
            'revaluationRequired' => $revaluationRequired,
            'locations' => $locations,
            'variants' => $variants,
            'parties' => $parties,
            'registers' => $registers,
            'operators' => $operators,
        ]);
    }
}
