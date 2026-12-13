<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReportRegistry
{
    /**
     * @return list<int>
     */
    public static function authorizedLocationIds(User $user, AuthorizationService $authorization, ?int $requestedLocationId = null): array
    {
        $locations = DB::table('locations')->pluck('id')->filter(
            fn ($id): bool => $authorization->allows($user, 'reports.view', (int) $id)
        )->map(fn ($id): int => (int) $id)->values()->all();

        if ($requestedLocationId !== null) {
            abort_unless(in_array($requestedLocationId, $locations, true), 403);

            return [$requestedLocationId];
        }

        return $locations;
    }

    public static function currency(): string
    {
        return (string) (DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR');
    }

    /**
     * Canonical definition of all 23 RS Section 12 baseline reports.
     *
     * @return array<string, array{
     *     title: string,
     *     controller: class-string,
     *     arguments: array<string, mixed>,
     *     permission: string|null,
     *     mode: 'range'|'as_of'|'live',
     *     filters: list<string>,
     * }>
     */
    public static function all(): array
    {
        return [
            'sales' => [
                'title' => 'Sales summary',
                'controller' => SalesSummaryController::class,
                'arguments' => [],
                'permission' => null,
                'mode' => 'range',
                'filters' => ['location_id', 'party_id', 'register_id', 'operator_id'],
            ],
            'sales-analysis' => [
                'title' => 'Sales analysis',
                'controller' => AnalysisReportController::class,
                'arguments' => ['type' => 'sales'],
                'permission' => null,
                'mode' => 'range',
                'filters' => ['location_id', 'item_variant_id', 'party_id', 'register_id', 'operator_id'],
            ],
            'invoices' => [
                'title' => 'Invoice register',
                'controller' => InvoiceRegisterController::class,
                'arguments' => [],
                'permission' => null,
                'mode' => 'as_of',
                'filters' => ['from', 'location_id', 'party_id', 'register_id', 'operator_id'],
            ],
            'customer-aging' => [
                'title' => 'Customer balances and aging',
                'controller' => PartyAgingController::class,
                'arguments' => ['party' => 'customer'],
                'permission' => 'parties.statements.view',
                'mode' => 'as_of',
                'filters' => ['party_id'],
            ],
            'collections' => [
                'title' => 'Customer collections',
                'controller' => FinanceRegisterController::class,
                'arguments' => ['type' => 'collections'],
                'permission' => 'parties.statements.view',
                'mode' => 'range',
                'filters' => ['location_id', 'party_id', 'operator_id'],
            ],
            'returns' => [
                'title' => 'Returns, credits and refunds',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'returns'],
                'permission' => null,
                'mode' => 'range',
                'filters' => ['location_id', 'party_id', 'operator_id'],
            ],
            'orders' => [
                'title' => 'Order fulfillment',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'orders'],
                'permission' => null,
                'mode' => 'range',
                'filters' => ['location_id', 'party_id', 'operator_id'],
            ],
            'stock' => [
                'title' => 'Stock summary',
                'controller' => StockSummaryController::class,
                'arguments' => [],
                'permission' => null,
                'mode' => 'live',
                'filters' => ['location_id', 'item_variant_id'],
            ],
            'stock-movements' => [
                'title' => 'Stock movement',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'stock-movements'],
                'permission' => null,
                'mode' => 'range',
                'filters' => ['location_id', 'item_variant_id', 'operator_id'],
            ],
            'reorder-aging' => [
                'title' => 'Reorder and inventory aging',
                'controller' => ReorderAgingController::class,
                'arguments' => [],
                'permission' => 'costs.view',
                'mode' => 'as_of',
                'filters' => ['location_id', 'item_variant_id'],
            ],
            'serials' => [
                'title' => 'Serial trace',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'serials'],
                'permission' => 'inventory.view',
                'mode' => 'range',
                'filters' => ['location_id', 'item_variant_id'],
            ],
            'stock-counts' => [
                'title' => 'Stock counts and adjustments',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'stock-counts'],
                'permission' => 'inventory.view',
                'mode' => 'range',
                'filters' => ['location_id', 'operator_id'],
            ],
            'inventory' => [
                'title' => 'FIFO valuation',
                'controller' => InventoryReportController::class,
                'arguments' => [],
                'permission' => 'costs.view',
                'mode' => 'as_of',
                'filters' => ['location_id', 'item_variant_id'],
            ],
            'gross-profit' => [
                'title' => 'Gross profit by item',
                'controller' => GrossProfitController::class,
                'arguments' => [],
                'permission' => 'margins.view',
                'mode' => 'range',
                'filters' => ['location_id', 'item_variant_id', 'party_id', 'register_id', 'operator_id'],
            ],
            'purchase-orders' => [
                'title' => 'Purchase order status',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'purchase-orders'],
                'permission' => 'purchasing.view',
                'mode' => 'range',
                'filters' => ['location_id', 'party_id', 'operator_id'],
            ],
            'purchase-analysis' => [
                'title' => 'Purchase analysis',
                'controller' => AnalysisReportController::class,
                'arguments' => ['type' => 'purchases'],
                'permission' => 'costs.view',
                'mode' => 'range',
                'filters' => ['location_id', 'item_variant_id', 'party_id', 'operator_id'],
            ],
            'supplier-bills' => [
                'title' => 'Supplier bill register',
                'controller' => FinanceRegisterController::class,
                'arguments' => ['type' => 'supplier-bills'],
                'permission' => 'parties.statements.view',
                'mode' => 'range',
                'filters' => ['party_id', 'operator_id'],
            ],
            'supplier-aging' => [
                'title' => 'Supplier balances and aging',
                'controller' => PartyAgingController::class,
                'arguments' => ['party' => 'supplier'],
                'permission' => 'parties.statements.view',
                'mode' => 'as_of',
                'filters' => ['party_id'],
            ],
            'supplier-payments' => [
                'title' => 'Supplier payments and credits',
                'controller' => FinanceRegisterController::class,
                'arguments' => ['type' => 'supplier-payments'],
                'permission' => 'parties.statements.view',
                'mode' => 'range',
                'filters' => ['party_id', 'operator_id'],
            ],
            'cash-sessions' => [
                'title' => 'Cash session closing',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'cash-sessions'],
                'permission' => 'sessions.view',
                'mode' => 'range',
                'filters' => ['location_id', 'register_id', 'operator_id'],
            ],
            'tenders' => [
                'title' => 'Tender reconciliation',
                'controller' => TenderReconciliationController::class,
                'arguments' => [],
                'permission' => 'sessions.view',
                'mode' => 'range',
                'filters' => ['location_id', 'register_id'],
            ],
            'activity' => [
                'title' => 'Activity and approvals',
                'controller' => OperationalRegisterController::class,
                'arguments' => ['type' => 'activity'],
                'permission' => 'identity.audit.view',
                'mode' => 'range',
                'filters' => ['operator_id'],
            ],
            'import-jobs' => [
                'title' => 'Import and recovery jobs',
                'controller' => ImportJobReportController::class,
                'arguments' => [],
                'permission' => 'manage-organization',
                'mode' => 'live',
                'filters' => [],
            ],
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     controller: class-string,
     *     arguments: array<string, mixed>,
     *     permission: string|null,
     *     mode: 'range'|'as_of'|'live',
     *     filters: list<string>,
     * }
     */
    public static function resolve(string $report, User $user): array
    {
        $definitions = self::all();
        abort_unless(isset($definitions[$report]), 404);
        $definition = $definitions[$report];
        if ($definition['permission'] !== null) {
            abort_unless($user->can($definition['permission']), 403);
        }

        return $definition;
    }

    /**
     * @return array<string, mixed>
     */
    public static function execute(string $report, Request $request): array
    {
        $definition = self::resolve($report, $request->user());
        $response = app()->call(
            [app($definition['controller']), '__invoke'],
            ['request' => $request, ...$definition['arguments']],
        );

        return $response->getData(true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public static function extractRows(array $payload): array
    {
        $rows = $payload['rows'] ?? $payload['batches'] ?? [];
        if ($rows !== []) {
            return $rows;
        }

        return collect($payload)->except(['rows', 'batches'])->map(fn ($value, $key): array => [
            'measure' => $key,
            'value' => $value,
        ])->values()->all();
    }
}
