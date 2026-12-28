<?php

namespace App\Domain\POS\Actions;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\ApprovalService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Parties\Services\CustomerCreditGuard;
use App\Domain\Payments\Actions\CustomerPaymentService;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Returns\Actions\CustomerReturnService;
use App\Domain\Sales\Actions\SalesService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Counter POS posting (FR-POS-01 to FR-POS-12).
 *
 * $permissions carries what the server granted the operator: allow_override, allow_discount,
 * allow_charge and allow_credit. Operators without a permission may still use a matching
 * approved exception, which is checked for quotes and consumed only when the sale posts.
 */
final class PosService
{
    public function __construct(
        private readonly SalesService $sales,
        private readonly CustomerPaymentService $payments,
        private readonly CustomerCreditGuard $creditGuard,
        private readonly InventoryLedger $inventory,
        private readonly CustomerFunds $funds,
        private readonly CustomerReturnService $returns,
        private readonly ApprovalService $approvals,
        private readonly OperationsAudit $audit,
    ) {}

    public function hold(User $actor, array $data, array $permissions = []): int
    {
        return DB::transaction(function () use ($actor, $data, $permissions): int {
            $register = $this->assignedRegister($actor, (int) $data['register_id']);
            $cartKey = $data['cart_key'] ?? (string) Str::uuid();
            $cart = DB::table('held_carts')->where('cart_key', $cartKey)->lockForUpdate()->first();
            if ($cart !== null && ((int) $cart->operator_id !== $actor->id || $cart->status !== 'held')) {
                throw new BusinessRuleException('This held cart cannot be changed.', 'held_cart_not_editable');
            }
            $quote = null;
            try {
                $quote = $this->quote($actor, $data + ['register_id' => $register->id], $permissions);
            } catch (BusinessRuleException) {
                // A cart may be held even if a price or discount must be reviewed at recall.
            }
            $cartId = $cart?->id ?? DB::table('held_carts')->insertGetId([
                'cart_key' => $cartKey, 'register_id' => $register->id, 'operator_id' => $actor->id,
                'customer_id' => $data['customer_id'] ?? null, 'status' => 'held', 'held_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('held_cart_lines')->where('held_cart_id', $cartId)->delete();
            foreach ($data['lines'] as $line) {
                DB::table('held_cart_lines')->insert([
                    'held_cart_id' => $cartId, 'item_variant_id' => $line['item_variant_id'],
                    'quantity' => ExactMath::formatQuantity(ExactMath::parseQuantity((string) $line['quantity'])),
                    'price_request' => json_encode(array_intersect_key($line, array_flip([
                        'override_unit_price_minor', 'override_reason', 'line_discount',
                    ])), JSON_THROW_ON_ERROR),
                    'serial_holding_ids' => empty($line['serial_holding_ids']) ? null : json_encode(array_values($line['serial_holding_ids']), JSON_THROW_ON_ERROR),
                ]);
            }
            DB::table('held_carts')->where('id', $cartId)->update([
                'customer_id' => $data['customer_id'] ?? null, 'status' => 'held', 'held_at' => now(),
                'quote_total_minor' => $quote['payable_minor'] ?? null,
                'quote_snapshot' => $quote === null ? null : json_encode(array_map(fn (array $line) => [
                    'item_variant_id' => $line['item_variant_id'], 'unit_price_minor' => $line['unit_price_minor'],
                    'total_minor' => $line['total_minor'],
                ], $quote['lines']), JSON_THROW_ON_ERROR),
                'document_discount' => empty($data['document_discount']) ? null : json_encode($data['document_discount'], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'POS', 'cart_held', 'held_cart', (int) $cartId, [
                'register_id' => $register->id, 'lines' => count($data['lines']), 'quote_total_minor' => $quote['payable_minor'] ?? null,
            ]);

            return (int) $cartId;
        }, 3);
    }

    /** Held carts of this operator, newest first, with creation time (FR-POS-05). */
    public function heldCarts(User $actor, ?int $registerId = null): array
    {
        return DB::table('held_carts as cart')->leftJoin('customers as customer', 'customer.id', '=', 'cart.customer_id')
            ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')
            ->join('users as operator', 'operator.id', '=', 'cart.operator_id')
            ->where('cart.operator_id', $actor->id)->where('cart.status', 'held')
            ->when($registerId !== null, fn ($query) => $query->where('cart.register_id', $registerId))
            ->orderByDesc('cart.held_at')
            ->get(['cart.id', 'cart.register_id', 'cart.customer_id', 'cart.held_at', 'cart.created_at', 'cart.quote_total_minor',
                'party.display_name as customer_name', 'operator.name as operator_name'])
            ->map(function ($cart): array {
                $cart->line_count = DB::table('held_cart_lines')->where('held_cart_id', $cart->id)->count();

                return (array) $cart;
            })->all();
    }

    public function discard(User $actor, int $cartId): void
    {
        DB::transaction(function () use ($actor, $cartId): void {
            $cart = DB::table('held_carts')->where('id', $cartId)->where('operator_id', $actor->id)->where('status', 'held')->lockForUpdate()->first();
            if ($cart === null) {
                throw new BusinessRuleException('Held cart not found.', 'held_cart_not_found');
            }
            DB::table('held_carts')->where('id', $cartId)->update(['status' => 'abandoned', 'abandoned_at' => now(), 'updated_at' => now()]);
            $this->audit->record($actor->id, 'POS', 'cart_abandoned', 'held_cart', $cartId);
        }, 3);
    }

    /**
     * Recalls a held cart and revalidates it against current items, stock, serials, prices and
     * the operator's permissions (FR-POS-06). Anything that changed is reported for review.
     */
    public function recall(User $actor, int $cartId, array $permissions = []): array
    {
        $cart = DB::table('held_carts')->where('id', $cartId)->where('operator_id', $actor->id)->where('status', 'held')->first();
        if ($cart === null) {
            throw new BusinessRuleException('Held cart not found.', 'held_cart_not_found');
        }
        $locationId = (int) DB::table('registers')->where('id', $cart->register_id)->value('location_id');
        $held = collect(json_decode((string) $cart->quote_snapshot, true) ?: [])->keyBy('item_variant_id');
        $issues = [];
        $lines = [];
        $rows = DB::table('held_cart_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')->where('line.held_cart_id', $cartId)->orderBy('line.id')
            ->get(['line.*', 'variant.sku', 'variant.active', 'variant.tracking_mode', 'item.active as item_active', 'item.name']);
        foreach ($rows as $row) {
            $request = json_decode((string) $row->price_request, true, 512, JSON_THROW_ON_ERROR) ?: [];
            $label = $row->name.' ('.$row->sku.')';
            if (! $row->active || ! $row->item_active) {
                $issues[] = ['type' => 'inactive', 'item_variant_id' => (int) $row->item_variant_id, 'message' => "{$label} is no longer active and was removed."];

                continue;
            }
            $quantity = ExactMath::parseQuantity((string) $row->quantity);
            $available = $this->inventory->available($locationId, (int) $row->item_variant_id);
            if ($available < $quantity) {
                $issues[] = ['type' => 'stock', 'item_variant_id' => (int) $row->item_variant_id,
                    'message' => "{$label}: only ".ExactMath::formatQuantity($available).' available now.'];
            }
            $serials = $row->serial_holding_ids === null ? [] : json_decode($row->serial_holding_ids, true, 512, JSON_THROW_ON_ERROR);
            if ($serials !== []) {
                $valid = DB::table('stock_serial_holdings')->whereIn('id', $serials)->where('active', true)
                    ->where('condition', 'sellable')->where('location_id', $locationId)->where('item_variant_id', $row->item_variant_id)
                    ->pluck('id')->map(fn ($id): int => (int) $id)->all();
                if (count($valid) !== count($serials)) {
                    $issues[] = ['type' => 'serial', 'item_variant_id' => (int) $row->item_variant_id,
                        'message' => "{$label}: a selected serial is no longer available. Select the serial again."];
                    $serials = $valid;
                }
            }
            if (isset($request['override_unit_price_minor']) && ! ($permissions['allow_override'] ?? false)) {
                $issues[] = ['type' => 'permission', 'item_variant_id' => (int) $row->item_variant_id, 'message' => "{$label}: the price override needs authorisation again and was removed."];
                unset($request['override_unit_price_minor'], $request['override_reason']);
            }
            if (isset($request['line_discount']) && ! ($permissions['allow_discount'] ?? false)) {
                $issues[] = ['type' => 'permission', 'item_variant_id' => (int) $row->item_variant_id, 'message' => "{$label}: the discount needs authorisation again and was removed."];
                unset($request['line_discount']);
            }
            $lines[] = $request + [
                'item_variant_id' => (int) $row->item_variant_id, 'quantity' => ExactMath::formatQuantity($quantity),
                'sku' => $row->sku, 'name' => $row->name, 'tracking_mode' => $row->tracking_mode, 'serial_holding_ids' => $serials,
            ];
        }
        $documentDiscount = json_decode((string) $cart->document_discount, true) ?: null;
        if ($documentDiscount !== null && ! ($permissions['allow_discount'] ?? false)) {
            $issues[] = ['type' => 'permission', 'item_variant_id' => null, 'message' => 'The sale discount needs authorisation again and was removed.'];
            $documentDiscount = null;
        }
        $quote = null;
        if ($lines !== []) {
            try {
                $quote = $this->sales->calculate(['customer_id' => $cart->customer_id, 'lines' => $lines, 'document_discount' => $documentDiscount] + $permissions);
                foreach ($quote['lines'] as $line) {
                    $before = $held->get($line['item_variant_id']);
                    if ($before !== null && (int) $before['unit_price_minor'] !== (int) $line['unit_price_minor']) {
                        $issues[] = ['type' => 'price', 'item_variant_id' => (int) $line['item_variant_id'],
                            'message' => "{$line['item_name']}: price changed from {$before['unit_price_minor']} to {$line['unit_price_minor']} (minor units)."];
                    }
                }
            } catch (BusinessRuleException $exception) {
                $issues[] = ['type' => 'pricing', 'item_variant_id' => null, 'message' => $exception->getMessage()];
            }
        }
        $current = $quote['payable_minor'] ?? null;

        return [
            'cart' => $cart, 'lines' => $lines, 'document_discount' => $documentDiscount, 'quote' => $quote, 'issues' => $issues,
            'held_total_minor' => $cart->quote_total_minor === null ? null : (int) $cart->quote_total_minor,
            'current_total_minor' => $current,
            'requires_review' => $issues !== [] || $current === null || (int) $cart->quote_total_minor !== $current,
        ];
    }

    /** Live amount breakdown for the cart; approvals are validated but not consumed. */
    public function quote(User $actor, array $data, array $permissions = []): array
    {
        $register = DB::table('registers')->where('id', $data['register_id'])->first();
        $flags = $this->grantedFlags($actor, $data, $permissions, (int) ($register->location_id ?? 0), (int) ($register->id ?? 0), false);

        return $this->sales->calculate($data + $flags + ['effective_date' => now()->toDateString()]);
    }

    public function complete(User $actor, array $data, array $permissions = []): array
    {
        $requestHash = hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR));
        try {
            return $this->postCompletion($actor, $data, $permissions, $requestHash);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent retry with the same request key won the race: return its result.
            $existing = DB::table('pos_completion_requests')->where('request_key', $data['request_key'])->first();
            if ($existing === null || ! hash_equals((string) $existing->request_hash, $requestHash)) {
                throw $exception;
            }

            return $this->result((int) $existing->invoice_id, (int) $existing->fulfillment_id, json_decode($existing->payment_ids, true, 512, JSON_THROW_ON_ERROR), true);
        }
    }

    /** Recovery lookup after a timeout, refresh or printer failure (FR-POS-12). */
    public function completionStatus(User $actor, string $requestKey): ?array
    {
        $existing = DB::table('pos_completion_requests')->where('request_key', $requestKey)
            ->where(fn ($query) => $query->where('operator_id', $actor->id)->orWhereNull('operator_id'))->first();

        return $existing === null ? null
            : $this->result((int) $existing->invoice_id, (int) $existing->fulfillment_id, json_decode($existing->payment_ids, true, 512, JSON_THROW_ON_ERROR), true);
    }

    public function receipt(int $invoiceId): array
    {
        $invoice = DB::table('sales_invoices as invoice')->leftJoin('registers as register', 'register.id', '=', 'invoice.register_id')
            ->leftJoin('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')
            ->join('users as cashier', 'cashier.id', '=', 'invoice.posted_by')
            ->where('invoice.id', $invoiceId)
            ->select(['invoice.*', 'register.name as register_name', 'register.receipt_header', 'register.receipt_footer',
                'party.display_name as customer_name', 'customer.account_number', 'cashier.name as cashier_name'])
            ->selectSub(DB::table('party_contacts')->select('value')->whereColumn('party_id', 'party.id')->where('type', 'phone')
                ->where('active', true)->orderByDesc('primary')->orderBy('id')->limit(1), 'customer_phone')
            ->first();
        if ($invoice === null) {
            throw new BusinessRuleException('Receipt not found.', 'receipt_not_found');
        }

        return [
            'invoice' => $invoice,
            'lines' => DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->orderBy('line_number')->get(),
            'tenders' => DB::table('sales_invoice_tenders as receipt')->join('tenders as tender', 'tender.id', '=', 'receipt.tender_id')
                ->where('receipt.sales_invoice_id', $invoiceId)->get(['receipt.*', 'tender.name', 'tender.type']),
            'settlements' => $this->settlements($invoiceId),
            'serials' => DB::table('sales_fulfillment_lines as line')->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
                ->where('fulfillment.sales_invoice_id', $invoiceId)->whereNotNull('line.serial_holding_ids')->get(['line.sales_invoice_line_id', 'line.serial_holding_ids'])
                ->mapWithKeys(fn ($line) => [(int) $line->sales_invoice_line_id => DB::table('stock_serial_holdings')
                    ->whereIn('id', json_decode($line->serial_holding_ids, true))->pluck('serial')->all()])->all(),
            'prints' => DB::table('receipt_print_events as event')->join('users as printer', 'printer.id', '=', 'event.printed_by')
                ->where('event.sales_invoice_id', $invoiceId)->orderBy('event.copy_number')->get(['event.*', 'printer.name as printer_name']),
            'outstanding_minor' => $this->funds->invoiceOutstanding($invoice),
        ];
    }

    /**
     * Records the original print or an authorised reprint with the original number (FR-POS-11).
     * Printing never posts money or stock, so a failed print is recovered by reprinting.
     */
    public function recordPrint(User $actor, int $invoiceId, ?string $reason, bool $canReprint): array
    {
        return DB::transaction(function () use ($actor, $invoiceId, $reason, $canReprint): array {
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            if ($invoice === null) {
                throw new BusinessRuleException('Receipt not found.', 'receipt_not_found');
            }
            $copies = DB::table('receipt_print_events')->where('sales_invoice_id', $invoiceId)->count();
            $kind = $copies === 0 ? 'original' : 'reprint';
            if ($kind === 'reprint' && ! $canReprint) {
                throw new BusinessRuleException('Reprinting a receipt requires reprint permission.', 'receipt_reprint_not_allowed');
            }
            if ($kind === 'reprint' && trim((string) $reason) === '') {
                throw new BusinessRuleException('Give a reason for the reprint, such as a printer jam.', 'receipt_reprint_reason_required');
            }
            $id = DB::table('receipt_print_events')->insertGetId([
                'sales_invoice_id' => $invoiceId, 'print_kind' => $kind, 'copy_number' => $copies + 1,
                'reason' => $reason ? trim($reason) : null, 'register_id' => $invoice->register_id,
                'printed_by' => $actor->id, 'created_at' => now(),
            ]);
            $this->audit->record($actor->id, 'POS', $kind === 'original' ? 'receipt_printed' : 'receipt_reprinted', 'sales_invoice', $invoiceId, [
                'copy_number' => $copies + 1, 'reason' => $reason,
            ]);

            return ['print_event_id' => $id, 'kind' => $kind, 'copy_number' => $copies + 1];
        }, 3);
    }

    private function postCompletion(User $actor, array $data, array $permissions, string $requestHash): array
    {
        return DB::transaction(function () use ($actor, $data, $permissions, $requestHash): array {
            $existing = DB::table('pos_completion_requests')->where('request_key', $data['request_key'])->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_hash, $requestHash)) {
                    throw new BusinessRuleException('This completion key was already used for different cart details.', 'pos_request_conflict');
                }

                return $this->result((int) $existing->invoice_id, (int) $existing->fulfillment_id, json_decode($existing->payment_ids, true, 512, JSON_THROW_ON_ERROR), true);
            }
            $register = DB::table('registers')->where('id', $data['register_id'])->where('active', true)->lockForUpdate()->first();
            $session = DB::table('cash_sessions')->where('id', $data['cash_session_id'])
                ->where('register_id', $data['register_id'])->where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if ($register === null || $session === null) {
                throw new BusinessRuleException('An open assigned register session is required to complete a sale.', 'pos_session_required');
            }
            $customerId = empty($data['customer_id']) ? null : (int) $data['customer_id'];
            $flags = $this->grantedFlags($actor, $data, $permissions, (int) $register->location_id, (int) $register->id, true);
            $calculation = $this->sales->calculate($data + $flags + ['effective_date' => now()->toDateString()]);
            $payable = (int) $calculation['payable_minor'];
            if (isset($data['expected_payable_minor']) && (int) $data['expected_payable_minor'] !== $payable) {
                throw new BusinessRuleException('The sale total changed to '.$payable.' minor units. Review the cart before completing.', 'pos_total_changed');
            }

            $tenders = array_values($data['tenders'] ?? []);
            $advances = array_values($data['advance_applications'] ?? []);
            $credits = array_values($data['credit_note_applications'] ?? []);
            $creditMinor = (int) ($data['credit_minor'] ?? 0);
            $settled = array_sum(array_map(fn (array $row): int => (int) $row['amount_minor'], array_merge($tenders, $advances, $credits))) + $creditMinor;
            if ($settled !== $payable) {
                throw new BusinessRuleException('Payments, credit and applied balances must equal the sale payable amount.', 'pos_tender_mismatch');
            }
            if (($advances !== [] || $creditMinor > 0) && $customerId === null) {
                throw new BusinessRuleException('A named customer is required for credit sales and advances.', 'named_customer_required');
            }
            $dueDate = null;
            if ($creditMinor > 0) {
                if (! ($permissions['allow_credit'] ?? false)) {
                    if (empty($data['credit_approval_id'])) {
                        throw new BusinessRuleException('A credit sale requires credit authorisation.', 'credit_sale_not_authorized');
                    }
                    $this->approvals->consume($actor, (int) $data['credit_approval_id'], PermissionCode::CreditSalesPost, (int) $register->location_id, (int) $register->id, $creditMinor);
                }
                $dueDate = $this->creditGuard->authorize($customerId, $creditMinor, now()->toDateString())['due_date'];
            }
            $preparedTenders = $this->prepareTenders($tenders);

            $invoiceId = $this->sales->createDirectInvoice($actor, [
                'posting_key' => $data['request_key'], 'location_id' => $register->location_id,
                'register_id' => $register->id, 'customer_id' => $customerId,
                'invoice_date' => now()->toDateString(), 'due_date' => $dueDate,
            ], $calculation);
            $invoiceLines = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->orderBy('line_number')->get();
            $submittedLines = array_values($data['lines']);
            $dispatchLines = [];
            foreach ($invoiceLines as $position => $invoiceLine) {
                $dispatchLines[] = [
                    'sales_invoice_line_id' => $invoiceLine->id, 'item_variant_id' => $invoiceLine->item_variant_id,
                    'quantity' => $invoiceLine->quantity, 'serial_holding_ids' => $submittedLines[$position]['serial_holding_ids'] ?? [],
                ];
            }
            $fulfillmentId = $this->sales->dispatch($actor, [
                'posting_key' => $data['request_key'], 'sales_invoice_id' => $invoiceId,
                'location_id' => $register->location_id, 'dispatch_date' => now()->toDateString(), 'lines' => $dispatchLines,
            ]);
            $invoiceNumber = DB::table('sales_invoices')->where('id', $invoiceId)->value('number');

            $paymentIds = [];
            foreach ($preparedTenders as $tender) {
                $tenderRecord = DB::table('sales_invoice_tenders')->insertGetId([
                    'sales_invoice_id' => $invoiceId, 'tender_id' => $tender['tender']->id, 'payment_account_id' => $tender['account']->id,
                    'cash_session_id' => $tender['tender']->type === 'cash' ? $session->id : null,
                    'tendered_minor' => $tender['tendered'], 'received_minor' => $tender['amount'], 'change_minor' => $tender['tendered'] - $tender['amount'],
                    'external_reference' => $tender['reference'], 'recorded_by' => $actor->id, 'recorded_at' => now(),
                ]);
                if ($customerId !== null) {
                    $paymentIds[] = $this->payments->record($actor, [
                        'posting_key' => (string) Str::uuid(), 'customer_id' => $customerId,
                        'tender_id' => $tender['tender']->id, 'register_id' => $register->id, 'cash_session_id' => $session->id,
                        'location_id' => $register->location_id, 'amount_minor' => $tender['amount'],
                        'external_reference' => $tender['reference'],
                        'allocations' => [['invoice_id' => $invoiceId, 'amount_minor' => $tender['amount']]],
                    ]);
                } elseif ($tender['tender']->type === 'cash') {
                    DB::table('cash_movements')->insert([
                        'cash_session_id' => $session->id, 'direction' => 'in', 'category' => 'pos_sale',
                        'amount_minor' => $tender['amount'], 'source_type' => 'sales_invoice_tender', 'source_id' => $tenderRecord,
                        'reference' => $invoiceNumber, 'operator_id' => $actor->id, 'confirmed_at' => now(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            foreach ($advances as $advance) {
                if ((int) $advance['amount_minor'] < 1 || (int) $advance['amount_minor'] > $this->funds->paymentAvailable((int) $advance['customer_payment_id'])) {
                    throw new BusinessRuleException('The advance applied exceeds the unallocated advance balance.', 'advance_exceeds_available');
                }
                $this->payments->allocate($actor, (int) $advance['customer_payment_id'], $invoiceId, (int) $advance['amount_minor']);
            }
            foreach ($credits as $credit) {
                $this->returns->applyCreditToInvoice($actor, (int) $credit['credit_note_id'], $invoiceId, (int) $credit['amount_minor']);
            }
            if (! empty($data['exchange_return_id'])) {
                $this->returns->linkExchange($actor, (int) $data['exchange_return_id'], $invoiceId);
            }

            DB::table('pos_completion_requests')->insert([
                'request_key' => $data['request_key'], 'request_hash' => $requestHash, 'operator_id' => $actor->id,
                'invoice_id' => $invoiceId, 'fulfillment_id' => $fulfillmentId,
                'payment_ids' => json_encode($paymentIds, JSON_THROW_ON_ERROR), 'completed_at' => now(),
            ]);
            if (! empty($data['held_cart_id'])) {
                $converted = DB::table('held_carts')->where('id', $data['held_cart_id'])->where('operator_id', $actor->id)
                    ->where('status', 'held')->update(['status' => 'converted', 'converted_at' => now(), 'updated_at' => now()]);
                if ($converted !== 1) {
                    throw new BusinessRuleException('The recalled cart is no longer held.', 'held_cart_not_found');
                }
            }
            $this->audit->record($actor->id, 'POS', 'counter_sale_completed', 'sales_invoice', $invoiceId, [
                'fulfillment_id' => $fulfillmentId, 'request_key' => $data['request_key'], 'payable_minor' => $payable,
                'tenders' => array_map(fn (array $tender) => ['tender_id' => $tender['tender']->id, 'amount_minor' => $tender['amount'], 'tendered_minor' => $tender['tendered']], $preparedTenders),
                'credit_minor' => $creditMinor, 'advances' => $advances, 'credit_notes' => $credits,
                'held_cart_id' => $data['held_cart_id'] ?? null, 'approvals' => $flags['consumed_approvals'],
            ]);

            $hasCash = collect($preparedTenders)->contains(
                fn (array $row): bool => $row['tender']->type === 'cash' && $row['amount'] > 0
            );

            return $this->result($invoiceId, $fulfillmentId, $paymentIds, false) + [
                'open_drawer' => $hasCash,
                'tendered' => collect($preparedTenders)->contains(fn (array $row): bool => $row['amount'] > 0),
            ];
        }, 3);
    }

    /**
     * Validates tender rows: cash may be over-tendered to give change; card and bank amounts must
     * equal the amount applied, so cash back is impossible (FR-POS-08).
     */
    private function prepareTenders(array $tenders): array
    {
        $prepared = [];
        $seen = [];
        foreach ($tenders as $tenderData) {
            $tender = DB::table('tenders')->where('id', $tenderData['tender_id'])->where('active', true)->where('register_enabled', true)->lockForUpdate()->first();
            $account = $tender?->payment_account_id === null ? null
                : DB::table('payment_accounts')->where('id', $tender->payment_account_id)->where('active', true)->first();
            $amount = (int) $tenderData['amount_minor'];
            $tendered = (int) ($tenderData['tendered_minor'] ?? $amount);
            $reference = trim((string) ($tenderData['external_reference'] ?? '')) ?: null;
            if ($tender === null || $account === null || $amount < 1 || isset($seen[$tender->id])) {
                throw new BusinessRuleException('A submitted tender is invalid or repeated.', 'invalid_pos_tender');
            }
            if ($tendered < $amount || ($tender->type !== 'cash' && $tendered !== $amount)) {
                throw new BusinessRuleException('Only cash can be over-tendered for change. Card and bank amounts must equal the amount applied.', 'pos_cash_back_not_allowed');
            }
            if ($tender->reference_required && $reference === null) {
                throw new BusinessRuleException("{$tender->name} requires the external authorisation or transfer reference.", 'invalid_pos_tender');
            }
            $seen[$tender->id] = true;
            $prepared[] = ['tender' => $tender, 'account' => $account, 'amount' => $amount, 'tendered' => $tendered, 'reference' => $reference];
        }

        return $prepared;
    }

    /**
     * Combines permissions with approved exceptions. When $consume is true the approvals are
     * consumed; otherwise they are only checked (for quotes).
     */
    private function grantedFlags(User $actor, array $data, array $permissions, int $locationId, int $registerId, bool $consume): array
    {
        $flags = [
            'allow_override' => (bool) ($permissions['allow_override'] ?? false),
            'allow_discount' => (bool) ($permissions['allow_discount'] ?? false),
            'allow_charge' => (bool) ($permissions['allow_charge'] ?? false),
            'consumed_approvals' => [],
        ];
        $use = function (int $approvalId, PermissionCode $permission, ?int $amount) use ($actor, $locationId, $registerId, $consume, &$flags): void {
            if ($consume) {
                $this->approvals->consume($actor, $approvalId, $permission, $locationId, $registerId, $amount);
                $flags['consumed_approvals'][] = $approvalId;
            } elseif (! $this->approvals->check($actor, $approvalId, $permission, $locationId, $registerId, $amount)) {
                throw new BusinessRuleException('The selected approval does not authorize this exact action.', 'approval_mismatch');
            }
        };
        $overrides = array_filter(array_values($data['lines'] ?? []), fn (array $line) => array_key_exists('override_unit_price_minor', $line));
        if (! $flags['allow_override'] && $overrides !== []) {
            foreach ($overrides as $line) {
                if (empty($line['override_approval_id'])) {
                    throw new BusinessRuleException('A price override requires authorization.', 'price_override_not_authorized');
                }
                $use((int) $line['override_approval_id'], PermissionCode::PricesOverride, (int) $line['override_unit_price_minor']);
            }
            $flags['allow_override'] = true;
        }
        $hasDiscount = ! empty($data['document_discount']) || collect($data['lines'] ?? [])->contains(fn (array $line) => ! empty($line['line_discount']));
        if (! $flags['allow_discount'] && $hasDiscount) {
            if (empty($data['discount_approval_id'])) {
                throw new BusinessRuleException('A discount requires authorization.', 'discount_not_authorized');
            }
            $preview = $this->sales->calculate($data + ['allow_override' => $flags['allow_override'], 'allow_discount' => true, 'allow_charge' => $flags['allow_charge']]);
            $use((int) $data['discount_approval_id'], PermissionCode::DiscountsApply, (int) $preview['line_discount_minor'] + (int) $preview['document_discount_minor']);
            $flags['allow_discount'] = true;
        }

        return $flags;
    }

    private function settlements(int $invoiceId): array
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();
        $rows = [];
        foreach (DB::table('customer_payment_allocations as allocation')->join('customer_payments as payment', 'payment.id', '=', 'allocation.customer_payment_id')
            ->where('allocation.sales_invoice_id', $invoiceId)->whereNull('allocation.reversed_at')
            ->get(['payment.number', 'allocation.amount_minor']) as $row) {
            $rows[] = ['type' => 'payment', 'reference' => $row->number, 'amount_minor' => (int) $row->amount_minor];
        }
        $creditUses = DB::table('credit_note_uses as use')->join('credit_notes as credit', 'credit.id', '=', 'use.credit_note_id')
            ->whereNull('use.reversed_at')
            ->where(fn ($query) => $query->where(fn ($sale) => $sale->where('use.use_type', 'sale')->where('use.source_id', $invoiceId))
                ->orWhere(fn ($ledger) => $ledger->where('use.use_type', 'invoice')->whereIn('use.source_id',
                    DB::table('customer_receivable_allocations')->where('debit_entry_id', $invoice?->receivable_entry_id ?? 0)->pluck('id'))))
            ->get(['credit.number', 'use.amount_minor']);
        foreach ($creditUses as $row) {
            $rows[] = ['type' => 'credit_note', 'reference' => $row->number, 'amount_minor' => (int) $row->amount_minor];
        }

        return $rows;
    }

    private function assignedRegister(User $actor, int $registerId): object
    {
        $register = DB::table('registers')->where('id', $registerId)->where('active', true)->first();
        if ($register === null || ! DB::table('register_staff')->where('user_id', $actor->id)->where('register_id', $registerId)->exists()) {
            throw new BusinessRuleException('You are not assigned to this register.', 'register_not_assigned');
        }

        return $register;
    }

    private function result(int $invoiceId, int $fulfillmentId, array $paymentIds, bool $replayed): array
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();
        $change = (int) DB::table('sales_invoice_tenders')->where('sales_invoice_id', $invoiceId)->sum('change_minor');

        return [
            'invoice_id' => $invoiceId, 'invoice_number' => $invoice->number,
            'fulfillment_id' => $fulfillmentId, 'payment_ids' => array_map('intval', $paymentIds),
            'total_minor' => (int) $invoice->total_minor, 'change_minor' => $change,
            'outstanding_minor' => $this->funds->invoiceOutstanding($invoice), 'replayed' => $replayed,
        ];
    }

    private function canonical(array $data): array
    {
        unset($data['allow_override'], $data['allow_discount'], $data['allow_charge'], $data['allow_credit']);
        ksort($data);

        return $data;
    }
}
