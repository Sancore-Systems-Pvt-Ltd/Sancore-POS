<?php

namespace App\Domain\Administration\Services;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Models\User;
use App\Shared\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * FR-ADM-06: actionable notifications for low stock, overdue balances, pending approvals, failed jobs and unresolved
 * posting conflicts (NFR-18).
 *
 * Notifications are derived from the same ledgers the screens use, so they clear themselves as soon as the
 * underlying condition is resolved (stock received, invoice paid, approval decided, job retried). Each one
 * links to its source record, and each user only sees what their permissions and locations allow.
 */
final class NotificationCenter
{
    private const LIMIT = 50;

    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    /** @return Collection<int, array{kind: string, severity: string, title: string, detail: string, url: string|null, at: string|null}> */
    public function for(User $user): Collection
    {
        return collect()
            ->concat($this->approvals($user))
            ->concat($this->lowStock($user))
            ->concat($this->overdueInvoices($user))
            ->concat($this->overdueBills($user))
            ->concat($this->failedJobs($user))
            ->concat($this->postingConflicts($user))
            ->concat($this->exports($user))
            ->values();
    }

    /** Cached count for the navigation badge; the notifications page itself is always computed fresh. */
    public function count(User $user): int
    {
        return Cache::remember("notifications.count.{$user->id}", 60, fn (): int => $this->for($user)->count());
    }

    private function approvals(User $user): Collection
    {
        if (! $this->authorization->allows($user, 'approvals.decide')) {
            return collect();
        }

        return DB::table('approvals as approval')->join('permissions as permission', 'permission.id', '=', 'approval.permission_id')
            ->join('users as requester', 'requester.id', '=', 'approval.requester_id')
            ->where('approval.status', 'pending')->where('approval.requester_id', '!=', $user->id)
            ->where(fn ($query) => $query->whereNull('approval.expires_at')->orWhere('approval.expires_at', '>', now()))
            ->orderBy('approval.requested_at')->limit(self::LIMIT)
            ->get(['approval.*', 'permission.name as permission_name', 'permission.code as permission_code', 'requester.name as requester_name'])
            ->filter(fn ($approval): bool => $this->authorization->allows($user, $approval->permission_code,
                $approval->location_id === null ? null : (int) $approval->location_id))
            ->map(fn ($approval): array => [
                'kind' => 'approval', 'severity' => 'warning',
                'title' => "Approval requested: {$approval->permission_name}",
                'detail' => trim("{$approval->requester_name} · ".($approval->amount_minor !== null ? Money::format((int) $approval->amount_minor).' · ' : '').$approval->reason, ' ·'),
                'url' => route('approvals.index'), 'at' => (string) $approval->requested_at,
            ])->values();
    }

    /** One grouped query per balance source per location, so the check stays cheap with a large catalogue (NFR-01, NFR-03). */
    private function lowStock(User $user): Collection
    {
        $locations = DB::table('locations')->where('active', true)->orderBy('name')->get(['id', 'name'])
            ->filter(fn ($location): bool => $this->authorization->allows($user, 'inventory.view', (int) $location->id));
        if ($locations->isEmpty()) {
            return collect();
        }
        $variants = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.active', true)->where('variant.tracking_mode', '!=', 'untracked')
            ->whereNotNull('variant.reorder_level')->where('variant.reorder_level', '>', 0)
            ->orderBy('variant.sku')->get(['variant.id', 'variant.sku', 'variant.reorder_level', 'item.name'])->keyBy('id');
        if ($variants->isEmpty()) {
            return collect();
        }
        $scaled = fn ($value): int => (int) round(((float) $value) * ExactMath::QUANTITY_SCALE);

        $items = collect();
        foreach ($locations as $location) {
            $opening = DB::table('opening_stock')->where('location_id', $location->id)->whereNotNull('item_variant_id')
                ->groupBy('item_variant_id')->selectRaw('item_variant_id, SUM(available_quantity) as quantity')->pluck('quantity', 'item_variant_id');
            $moved = DB::table('stock_movements')->where('location_id', $location->id)->where('condition', 'sellable')
                ->groupBy('item_variant_id')->selectRaw('item_variant_id, SUM(quantity) as quantity')->pluck('quantity', 'item_variant_id');
            $reserved = DB::table('stock_reservations')->where('location_id', $location->id)->where('status', 'active')
                ->groupBy('item_variant_id')->selectRaw('item_variant_id, SUM(GREATEST(quantity - consumed_quantity - released_quantity, 0)) as quantity')
                ->pluck('quantity', 'item_variant_id');
            foreach ($variants as $id => $variant) {
                $available = max(0, $scaled($opening[$id] ?? 0) + $scaled($moved[$id] ?? 0) - $scaled($reserved[$id] ?? 0));
                if ($available > ExactMath::parseQuantity((string) $variant->reorder_level)) {
                    continue;
                }
                $items->push([
                    'kind' => 'low_stock', 'severity' => $available <= 0 ? 'danger' : 'warning',
                    'title' => "Low stock: {$variant->sku} {$variant->name}",
                    'detail' => "{$location->name} · available ".Money::quantity(ExactMath::formatQuantity($available))
                        .' · reorder level '.Money::quantity((string) $variant->reorder_level),
                    'url' => route('inventory.items.show', ['variant' => $id, 'location_id' => $location->id]), 'at' => null,
                ]);
                if ($items->count() >= self::LIMIT) {
                    return $items;
                }
            }
        }

        return $items;
    }

    private function overdueInvoices(User $user): Collection
    {
        $locations = DB::table('locations')->pluck('id')
            ->filter(fn ($id): bool => $this->authorization->allows($user, 'payments.view', (int) $id))->values();
        if ($locations->isEmpty()) {
            return collect();
        }
        // Outstanding = invoice total less live (unreversed) receivable allocations, the same rule as CustomerFunds.
        $allocated = DB::table('customer_receivable_allocations')->whereColumn('debit_entry_id', 'invoice.receivable_entry_id')
            ->whereNull('reversed_at')->selectRaw('COALESCE(SUM(amount_minor), 0)');

        return DB::query()->fromSub(
            DB::table('sales_invoices as invoice')->leftJoin('customers as customer', 'customer.id', '=', 'invoice.customer_id')
                ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')
                ->where('invoice.status', 'posted')->whereNotNull('invoice.receivable_entry_id')
                ->whereNotNull('invoice.due_date')->where('invoice.due_date', '<', now()->toDateString())
                ->whereIn('invoice.location_id', $locations)
                ->select(['invoice.id', 'invoice.number', 'invoice.due_date', 'invoice.currency', 'invoice.total_minor', 'party.display_name as customer_name'])
                ->selectSub($allocated, 'allocated_minor'), 'overdue')
            ->whereRaw('total_minor > allocated_minor')->orderBy('due_date')->limit(self::LIMIT)->get()
            ->map(fn ($invoice): array => [
                'kind' => 'overdue_invoice', 'severity' => 'danger',
                'title' => "Overdue invoice {$invoice->number}",
                'detail' => ($invoice->customer_name ?? 'Customer').' · due '.$invoice->due_date
                    .' · outstanding '.Money::format((int) $invoice->total_minor - (int) $invoice->allocated_minor, $invoice->currency),
                'url' => route('sales.invoices.show', $invoice->id), 'at' => (string) $invoice->due_date,
            ]);
    }

    private function overdueBills(User $user): Collection
    {
        if (! $this->authorization->allows($user, 'billing.view')) {
            return collect();
        }

        return DB::table('supplier_bills as bill')->join('supplier_payable_entries as entry', 'entry.id', '=', 'bill.payable_entry_id')
            ->leftJoin('suppliers as supplier', 'supplier.id', '=', 'bill.supplier_id')
            ->where('bill.status', 'posted')->where('bill.due_date', '<', now()->toDateString())
            ->select(['bill.id', 'bill.number', 'bill.due_date', 'bill.currency', 'supplier.name as supplier_name', 'entry.amount_minor'])
            ->selectSub(DB::table('supplier_payable_allocations')->whereColumn('credit_entry_id', 'entry.id')->whereNull('reversed_at')
                ->selectRaw('COALESCE(SUM(amount_minor), 0)'), 'allocated_minor')
            ->orderBy('bill.due_date')->limit(500)->get()
            ->filter(fn ($bill): bool => (int) $bill->amount_minor - (int) $bill->allocated_minor > 0)
            ->take(self::LIMIT)
            ->map(fn ($bill): array => [
                'kind' => 'overdue_bill', 'severity' => 'danger',
                'title' => "Supplier bill {$bill->number} overdue",
                'detail' => ($bill->supplier_name ?? 'Supplier').' · due '.$bill->due_date
                    .' · unpaid '.Money::format((int) $bill->amount_minor - (int) $bill->allocated_minor, $bill->currency),
                'url' => route('billing.index'), 'at' => (string) $bill->due_date,
            ])->values();
    }

    private function failedJobs(User $user): Collection
    {
        if (! $this->authorization->allows($user, 'administration.jobs.view')) {
            return collect();
        }

        return DB::table('failed_jobs')->latest('failed_at')->limit(self::LIMIT)->get()
            ->map(function ($job): array {
                $payload = json_decode((string) $job->payload, true) ?: [];

                return [
                    'kind' => 'failed_job', 'severity' => 'danger',
                    'title' => 'Background job failed: '.($payload['displayName'] ?? 'unknown job'),
                    'detail' => "Queue {$job->queue} · ".strtok((string) $job->exception, "\n"),
                    'url' => route('notifications.failed-jobs.show', $job->uuid), 'at' => (string) $job->failed_at,
                ];
            });
    }

    /** NFR-18: rejected postings that clashed with other activity, until an administrator records the resolution. */
    private function postingConflicts(User $user): Collection
    {
        if (! $this->authorization->allows($user, 'administration.jobs.view')) {
            return collect();
        }

        return DB::table('posting_conflicts as conflict')->leftJoin('users as actor', 'actor.id', '=', 'conflict.actor_id')
            ->whereNull('conflict.resolved_at')->latest('conflict.occurred_at')->limit(self::LIMIT)
            ->get(['conflict.*', 'actor.name as actor_name'])
            ->map(fn ($conflict): array => [
                'kind' => 'posting_conflict', 'severity' => 'danger',
                'title' => 'Posting rejected: '.str_replace('_', ' ', (string) $conflict->rule_code),
                'detail' => ($conflict->actor_name ?? 'Unknown user').' · '.$conflict->method.' '.$conflict->path.' · '.$conflict->message,
                'url' => route('notifications.posting-conflicts.show', $conflict->id), 'at' => (string) $conflict->occurred_at,
            ]);
    }

    private function exports(User $user): Collection
    {
        return DB::table('async_exports')->where('user_id', $user->id)->latest('created_at')->limit(10)->get()
            ->map(fn ($export): array => [
                'kind' => 'export', 'severity' => $export->status === 'failed' ? 'danger' : 'info',
                'title' => "Export {$export->name}: {$export->status}",
                'detail' => $export->status === 'ready' ? 'Private CSV is ready to download.' : ($export->error ?: 'Queued for background processing.'),
                'url' => $export->status === 'ready' ? route('exports.download', $export->id) : route('exports.show', $export->id),
                'at' => (string) $export->created_at,
            ]);
    }
}
