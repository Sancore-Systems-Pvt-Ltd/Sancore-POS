<?php

namespace App\Domain\Audit\Services;

use App\Shared\Support\AuditRedactor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Read-only access to the unified `audit_log` view (FR-ADM-03, FR-ADM-04).
 * Every module keeps writing its own append-only table; this reads them together.
 */
final class AuditLog
{
    public const MODULES = [
        'SET' => 'Business setup', 'IAM' => 'Identity and access', 'CAT' => 'Catalogue', 'PRC' => 'Pricing and tax',
        'PAR' => 'Customers and suppliers', 'PUR' => 'Purchasing', 'BIL' => 'Supplier billing', 'POS' => 'Counter POS',
        'SAL' => 'Sales orders', 'PAY' => 'Customer payments', 'RET' => 'Returns', 'SES' => 'Cash sessions',
        'INV' => 'Inventory', 'VAL' => 'Valuation and periods', 'ADM' => 'Administration',
    ];

    /** @param array<string, mixed> $filters */
    public function search(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        return $this->query($filters)
            ->orderByDesc('log.created_at')->orderByDesc('log.event_id')
            ->paginate($perPage)->withQueryString()
            ->through(fn (object $event): object => $this->present($event));
    }

    public function find(string $source, int $eventId): ?object
    {
        $event = $this->base()->where('log.source', $source)->where('log.event_id', $eventId)->first();

        return $event === null ? null : $this->present($event);
    }

    /** Other events recorded against the same subject, newest first. */
    public function related(object $event, int $limit = 25): Collection
    {
        return $this->base()
            ->where('log.subject_type', $event->subject_type)->where('log.subject_id', $event->subject_id)
            ->where(fn (Builder $query) => $query->where('log.source', '!=', $event->source)->orWhere('log.event_id', '!=', $event->event_id))
            ->orderByDesc('log.created_at')->limit($limit)->get()
            ->map(fn (object $row): object => $this->present($row));
    }

    /** @return list<string> */
    public function actions(): array
    {
        return DB::table('audit_log')->distinct()->orderBy('action')->pluck('action')->all();
    }

    /** @param array<string, mixed> $filters */
    private function query(array $filters): Builder
    {
        return $this->base()
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where('log.created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where('log.created_at', '<=', $to.' 23:59:59'))
            ->when($filters['module'] ?? null, fn (Builder $q, string $module) => $q->where('log.module', $module))
            ->when($filters['action'] ?? null, fn (Builder $q, string $action) => $q->where('log.action', $action))
            ->when($filters['actor_id'] ?? null, fn (Builder $q, int|string $actor) => $q->where('log.actor_id', (int) $actor))
            ->when($filters['subject_type'] ?? null, fn (Builder $q, string $type) => $q->where('log.subject_type', $type))
            ->when($filters['subject_id'] ?? null, fn (Builder $q, int|string $id) => $q->where('log.subject_id', (int) $id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $term) => $q->where('log.details', 'like', '%'.addcslashes($term, '%_\\').'%'));
    }

    private function base(): Builder
    {
        return DB::table('audit_log as log')->leftJoin('users as actor', 'actor.id', '=', 'log.actor_id')
            ->select(['log.*', 'actor.name as actor_name']);
    }

    private function present(object $event): object
    {
        $details = AuditRedactor::clean(json_decode((string) $event->details, true) ?: []);
        $event->details = $details;
        $event->module_label = self::MODULES[$event->module] ?? $event->module;
        $event->reason = $this->first($details, ['reason', 'note', 'variance_reason', 'reversal_reason', 'removal_reason']);
        $event->effective_date = $this->first($details, ['effective_date', 'business_date', 'invoice_date', 'receipt_date', 'bill_date', 'payment_date']);
        $event->before = is_array($details['before'] ?? null) ? $details['before'] : null;
        $event->after = is_array($details['after'] ?? null) ? $details['after'] : null;
        $event->subject_url = $this->subjectUrl((string) $event->subject_type, (int) $event->subject_id);

        return $event;
    }

    private function first(array $details, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($details[$key]) && is_scalar($details[$key]) && (string) $details[$key] !== '') {
                return (string) $details[$key];
            }
        }

        return null;
    }

    /** Drill-down from an event to the record it describes, where that record has a screen. */
    private function subjectUrl(string $type, int $id): ?string
    {
        $routes = [
            'sales_invoice' => ['sales.invoices.show', ['invoice' => $id]],
            'invoice' => ['sales.invoices.show', ['invoice' => $id]],
            'sales_order' => ['sales.orders.show', ['order' => $id]],
            'customer_payment' => ['payments.show', ['payment' => $id]],
            'customer_return' => ['returns.show', ['return' => $id]],
            'cash_session' => ['sessions.show', ['session' => $id]],
            'stock_count' => ['inventory.counts.show', ['count' => $id]],
            'item' => ['catalogue.items.show', ['item' => $id]],
            'party' => ['parties.index', ['party' => $id]],
            'purchase_order' => ['purchasing.index', ['order' => $id]],
            'reporting_period' => ['valuation.periods.index', []],
        ];
        if (! isset($routes[$type]) || ! Route::has($routes[$type][0])) {
            return null;
        }

        return route($routes[$type][0], $routes[$type][1]);
    }
}
