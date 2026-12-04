<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $today = now()->toDateString();
        $settings = DB::table('business_settings')->where('id', 1)->first();

        $salesToday = DB::table('sales_invoices')
            ->where('invoice_date', $today)
            ->where('status', 'posted');

        $metrics = [
            'sales_count' => (clone $salesToday)->count(),
            'sales_minor' => (int) (clone $salesToday)->sum('total_minor'),
            'open_orders' => DB::table('sales_orders')->whereIn('status', ['draft', 'confirmed', 'partially_fulfilled'])->count(),
            'active_sessions' => DB::table('cash_sessions')->whereIn('status', ['open', 'counted', 'closed'])->count(),
            'pending_returns' => DB::table('customer_returns')->whereIn('status', ['requested', 'approved'])->count(),
            'pending_approvals' => DB::table('approvals')->where('status', 'pending')->count(),
            'active_items' => DB::table('item_variants')->where('active', true)->count(),
            'active_staff' => DB::table('users')->where('active', true)->count(),
            'locations' => DB::table('locations')->where('active', true)->count(),
            'registers' => DB::table('registers')->where('active', true)->count(),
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
