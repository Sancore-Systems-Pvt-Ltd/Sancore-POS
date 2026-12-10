<?php

namespace App\Domain\Parties\Queries;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds customers by name, account number or mobile number, and lists what they bought. A phone search compares the
 * last nine digits, so "077 123 4567", "0771234567" and "+94771234567" find the same customer.
 */
final class CustomerDirectory
{
    public const PHONE_MATCH_DIGITS = 9;

    /** @return Collection<int, object> */
    public function search(string $term, int $limit = 10): Collection
    {
        $term = trim($term);
        $query = $this->base()->where('customer.active', true)->where('party.active', true);
        if ($term !== '') {
            $digits = (string) preg_replace('/\D/', '', $term);
            $query->where(function (Builder $match) use ($term, $digits): void {
                $match->where('party.display_name', 'like', '%'.$this->like($term).'%')
                    ->orWhere('customer.account_number', 'like', $this->like($term).'%');
                if (strlen($digits) >= 3) {
                    $match->orWhereExists(fn (Builder $exists) => $exists->from('party_contacts as phone')
                        ->whereColumn('phone.party_id', 'party.id')->where('phone.type', 'phone')->where('phone.active', true)
                        ->where('phone.normalized_value', 'like', '%'.$this->phoneTail($digits).'%'));
                }
            });
        }

        return $query->orderByRaw('last_purchase_at IS NULL')->orderByDesc('last_purchase_at')->orderBy('party.display_name')
            ->limit(max(1, min(50, $limit)))->get();
    }

    /** All customers for the directory page, newest buyers first. */
    public function paginate(string $term, int $perPage = 25): LengthAwarePaginator
    {
        $term = trim($term);
        $query = $this->base();
        if ($term !== '') {
            $ids = $this->search($term, 50)->pluck('id');
            $query->whereIn('customer.id', $ids);
        }

        return $query->orderByRaw('last_purchase_at IS NULL')->orderByDesc('last_purchase_at')->orderBy('party.display_name')
            ->paginate($perPage)->withQueryString();
    }

    /** The active customer who already uses this mobile number, if any. */
    public function byPhone(string $phone): ?object
    {
        $digits = (string) preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 7) {
            return null;
        }

        return $this->base()->where('customer.active', true)->where('party.active', true)
            ->whereExists(fn (Builder $exists) => $exists->from('party_contacts as phone')
                ->whereColumn('phone.party_id', 'party.id')->where('phone.type', 'phone')->where('phone.active', true)
                ->where('phone.normalized_value', 'like', '%'.$this->phoneTail($digits)))
            ->first();
    }

    public function find(int $customerId): ?object
    {
        $customer = $this->base()->where('customer.id', $customerId)->first();
        if ($customer === null) {
            return null;
        }
        $customer->contacts = DB::table('party_contacts')->where('party_id', $customer->party_id)->where('active', true)
            ->orderByDesc('primary')->orderBy('type')->get(['type', 'label', 'value', 'primary']);
        $customer->addresses = DB::table('party_addresses')->where('party_id', $customer->party_id)->where('active', true)
            ->orderByDesc('primary')->get();
        $customer->total_spent_minor = (int) DB::table('sales_invoices')->where('customer_id', $customerId)->where('status', 'posted')->sum('total_minor');

        return $customer;
    }

    /** Posted invoices for the customer, newest first, each with a short list of what was bought. */
    public function history(int $customerId, int $perPage = 20): LengthAwarePaginator
    {
        $page = DB::table('sales_invoices as invoice')->leftJoin('registers as register', 'register.id', '=', 'invoice.register_id')
            ->join('users as cashier', 'cashier.id', '=', 'invoice.posted_by')
            ->where('invoice.customer_id', $customerId)
            ->orderByDesc('invoice.posted_at')->orderByDesc('invoice.id')
            ->select(['invoice.id', 'invoice.number', 'invoice.status', 'invoice.invoice_date', 'invoice.posted_at', 'invoice.total_minor',
                'invoice.discount_minor', 'invoice.currency', 'invoice.register_id', 'register.name as register_name', 'cashier.name as cashier_name'])
            ->paginate($perPage, ['*'], 'page')->withQueryString();

        $lines = DB::table('sales_invoice_lines')->whereIn('sales_invoice_id', collect($page->items())->pluck('id'))
            ->orderBy('line_number')->get(['sales_invoice_id', 'description', 'sku', 'quantity', 'total_minor'])->groupBy('sales_invoice_id');
        foreach ($page->items() as $invoice) {
            $invoice->lines = $lines[$invoice->id] ?? collect();
        }

        return $page;
    }

    private function base(): Builder
    {
        $phone = DB::table('party_contacts')->select('value')->whereColumn('party_id', 'party.id')->where('type', 'phone')
            ->where('active', true)->orderByDesc('primary')->orderBy('id')->limit(1);
        $email = DB::table('party_contacts')->select('value')->whereColumn('party_id', 'party.id')->where('type', 'email')
            ->where('active', true)->orderByDesc('primary')->orderBy('id')->limit(1);
        $lastPurchase = DB::table('sales_invoices')->selectRaw('MAX(posted_at)')->whereColumn('customer_id', 'customer.id');
        $purchases = DB::table('sales_invoices')->selectRaw('COUNT(*)')->whereColumn('customer_id', 'customer.id')->where('status', 'posted');

        return DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->select(['customer.id', 'customer.party_id', 'customer.account_number', 'customer.active', 'party.display_name',
                'party.type', 'party.created_at'])
            ->selectSub($phone, 'phone')->selectSub($email, 'email')
            ->selectSub($lastPurchase, 'last_purchase_at')->selectSub($purchases, 'purchase_count');
    }

    private function phoneTail(string $digits): string
    {
        return strlen($digits) > self::PHONE_MATCH_DIGITS ? substr($digits, -self::PHONE_MATCH_DIGITS) : $digits;
    }

    private function like(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
