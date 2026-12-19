<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function __invoke(Request $request, InventoryLedger $inventory, AuthorizationService $authorization): View
    {
        $user = $request->user();
        $today = now()->toDateString();
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $stockExceptions = 0;
        $locations = [];
        if ($authorization->allows($user, 'reports.view')) {
            $locations = DB::table('locations')->where('active', true)->pluck('id')->filter(
                fn ($id): bool => $authorization->allows($user, 'reports.view', (int) $id)
            )->map(fn ($id): int => (int) $id)->values()->all();
            $reorderItems = DB::table('item_variants')->where('active', true)->whereNotNull('reorder_level')
                ->get(['id', 'reorder_level']);
            // One grouped balance read for every item (NFR-03); an item with no stock rows has nothing available.
            $balances = $inventory->balances($locations);
            foreach ($locations as $location) {
                foreach ($reorderItems as $item) {
                    $balance = $balances[$location.':'.$item->id] ?? null;
                    $available = $balance === null ? 0 : max(0, $balance['sellable'] - $balance['reserved']);
                    if ($available <= ExactMath::parseQuantity((string) $item->reorder_level)) {
                        $stockExceptions++;
                    }
                }
            }
        }

        $salesToday = DB::table('sales_invoices')
            ->where('invoice_date', $today)
            ->where('status', 'posted')
            ->when($locations !== [], fn ($query) => $query->whereIn('location_id', $locations));

        $creditsToday = (int) DB::table('credit_notes as credit')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'credit.sales_invoice_id')
            ->where('credit.status', 'posted')
            ->whereDate('credit.posted_at', $today)
            ->when($locations !== [], fn ($query) => $query->whereIn('invoice.location_id', $locations))
            ->sum('credit.amount_minor');

        $metrics = [
            'sales_count' => (clone $salesToday)->count(),
            'sales_minor' => (int) (clone $salesToday)->sum('total_minor') - $creditsToday,
            'open_orders' => DB::table('sales_orders')->whereIn('status', ['draft', 'confirmed', 'partially_fulfilled'])->count(),
            'active_sessions' => DB::table('cash_sessions')->whereIn('status', ['open', 'counted', 'closed'])->count(),
            'pending_returns' => DB::table('customer_returns')->whereIn('status', ['requested', 'approved'])->count(),
            'pending_approvals' => DB::table('approvals')->where('status', 'pending')->count(),
            'active_items' => DB::table('item_variants')->where('active', true)->count(),
            'active_staff' => DB::table('users')->where('active', true)->count(),
            'locations' => DB::table('locations')->where('active', true)->count(),
            'registers' => DB::table('registers')->where('active', true)->count(),
            'customer_due_minor' => max(0, (int) DB::table('customer_receivable_entries')
                ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount_minor ELSE -amount_minor END) as balance")
                ->value('balance')),
            'supplier_due_minor' => max(0, (int) DB::table('supplier_payable_entries')
                ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) as balance")
                ->value('balance')),
            'cash_variance_minor' => (int) DB::table('cash_sessions as session')
                ->join('registers as register', 'register.id', '=', 'session.register_id')
                ->whereDate('session.closed_at', $today)
                ->when($locations !== [], fn ($query) => $query->whereIn('register.location_id', $locations))
                ->sum('session.variance_minor'),
            'stock_exceptions' => $stockExceptions,
        ];

        $quickActions = collect([
            ['permission' => 'pos.view', 'route' => 'pos.index', 'label' => 'Open counter', 'description' => 'Start or continue a sale', 'tone' => 'primary'],
            ['permission' => 'sales.orders.manage', 'route' => 'sales.index', 'label' => 'Create sales order', 'description' => 'Reserve stock for a customer', 'tone' => 'neutral'],
            ['permission' => 'payments.customer.create', 'route' => 'payments.index', 'label' => 'Record payment', 'description' => 'Allocate a customer receipt', 'tone' => 'neutral'],
            ['permission' => 'inventory.counts.manage', 'route' => 'inventory.index', 'label' => 'Start stock count', 'description' => 'Review and correct quantities', 'tone' => 'neutral'],
            ['permission' => 'purchasing.view', 'route' => 'purchasing.index', 'label' => 'Open purchasing', 'description' => 'Orders and goods receipts', 'tone' => 'neutral'],
            ['permission' => 'manage-organization', 'route' => 'organization.show', 'label' => 'Business settings', 'description' => 'Locations, registers and tenders', 'tone' => 'neutral'],
        ])->filter(fn (array $action): bool => $user->can($action['permission']))->values();

        $activity = DB::table('operations_audit_events as event')
            ->leftJoin('users as actor', 'actor.id', '=', 'event.actor_id')
            ->latest('event.id')
            ->limit(8)
            ->get([
                'event.module', 'event.action', 'event.subject_type', 'event.subject_id',
                'event.created_at', 'actor.name as actor_name',
            ]);

        return view('dashboard.index', [
            'settings' => $settings,
            'metrics' => $metrics,
            'quickActions' => $quickActions,
            'activity' => $activity,
            'currency' => $settings?->currency ?? 'LKR',
        ]);
    }
}
