<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SalesService
{
    public function __construct(
        private readonly InventoryLedger $inventory,
        private readonly FifoCosting $costing,
        private readonly PricingCalculator $pricing,
        private readonly AccountLedger $ledger,
        private readonly AllocateSalesNumber $numbers,
        private readonly OperationsAudit $audit,
        private readonly PeriodGuard $periods,
    ) {}

    public function createOrder(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            [$customer, $location, $address] = $this->orderScope($data);
            $calculation = $this->calculate($data);
            $id = DB::table('sales_orders')->insertGetId($this->orderHeader($data, $calculation, $address) + [
                'location_id' => $location->id, 'customer_id' => $customer->id, 'status' => 'draft',
                'created_by' => $actor->id, 'created_at' => now(),
            ]);
            $this->insertOrderLines($id, $calculation);
            $this->audit->record($actor->id, 'SAL', 'sales_order_created', 'sales_order', $id, ['total_minor' => $calculation['payable_minor']]);

            return $id;
        }, 3);
    }

    /** Draft orders may be edited freely; confirmed orders are changed only by cancellation (FR-SAL-01). */
    public function updateOrder(User $actor, int $orderId, array $data): void
    {
        DB::transaction(function () use ($actor, $orderId, $data): void {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || $order->status !== 'draft') {
                throw new BusinessRuleException('Only a draft sales order can be edited.', 'sales_order_not_draft');
            }
            [$customer, $location, $address] = $this->orderScope($data);
            $calculation = $this->calculate($data);
            DB::table('sales_order_lines')->where('sales_order_id', $orderId)->delete();
            DB::table('sales_orders')->where('id', $orderId)->update($this->orderHeader($data, $calculation, $address) + [
                'location_id' => $location->id, 'customer_id' => $customer->id,
            ]);
            $this->insertOrderLines($orderId, $calculation);
            $this->audit->record($actor->id, 'SAL', 'sales_order_updated', 'sales_order', $orderId, [
                'previous_total_minor' => (int) $order->total_minor, 'total_minor' => $calculation['payable_minor'],
            ]);
        }, 3);
    }

    /** Tries to reserve stock for confirmed lines that were short when confirmed (FR-SAL-03). */
    public function topUpReservations(User $actor, int $orderId): array
    {
        return DB::transaction(function () use ($actor, $orderId): array {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || ! in_array($order->status, ['confirmed', 'partially_fulfilled'], true)) {
                throw new BusinessRuleException('Only an open confirmed order can reserve more stock.', 'sales_order_not_open');
            }
            $added = [];
            foreach (DB::table('sales_order_lines')->where('sales_order_id', $orderId)->orderBy('line_number')->lockForUpdate()->get() as $line) {
                $needed = $this->outstanding($line) - $this->inventory->remainingReservation((int) $line->id);
                if ($needed <= 0) {
                    continue;
                }
                $extra = $this->inventory->increaseReservation($actor, (int) $order->location_id, (int) $line->item_variant_id, (int) $line->id, $needed);
                if ($extra > 0) {
                    $next = ExactMath::parseQuantity((string) $line->reserved_quantity) + $extra;
                    DB::table('sales_order_lines')->where('id', $line->id)->update(['reserved_quantity' => ExactMath::formatQuantity($next)]);
                }
                $added[] = ['line_id' => (int) $line->id, 'added' => ExactMath::formatQuantity($extra), 'shortage' => ExactMath::formatQuantity($needed - $extra)];
            }
            $this->audit->record($actor->id, 'SAL', 'sales_order_reservations_topped_up', 'sales_order', $orderId, ['lines' => $added]);

            return $added;
        }, 3);
    }

    /** Records packed quantities from reserved stock; packing never moves stock (FR-SAL-05). */
    public function pack(User $actor, int $orderId, array $lines, ?string $packageReference = null): void
    {
        DB::transaction(function () use ($actor, $orderId, $lines, $packageReference): void {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || ! in_array($order->status, ['confirmed', 'partially_fulfilled'], true)) {
                throw new BusinessRuleException('Only an open confirmed order can be packed.', 'sales_order_not_open');
            }
            $packed = 0;
            foreach ($lines as $submitted) {
                $quantity = ExactMath::parseQuantity((string) ($submitted['quantity'] ?? '0'));
                if ($quantity === 0) {
                    continue;
                }
                $line = DB::table('sales_order_lines')->where('id', $submitted['sales_order_line_id'])->where('sales_order_id', $orderId)->lockForUpdate()->first();
                if ($line === null || $quantity < 0) {
                    throw new BusinessRuleException('Each packed line must belong to this order.', 'invalid_sales_order_line');
                }
                $next = ExactMath::parseQuantity((string) $line->packed_quantity) + $quantity;
                if ($next > $this->outstanding($line) || $next > $this->inventory->remainingReservation((int) $line->id)) {
                    throw new BusinessRuleException("Line {$line->line_number}: only reserved, undispatched quantity can be packed.", 'pack_quantity_exceeded');
                }
                DB::table('sales_order_lines')->where('id', $line->id)->update(['packed_quantity' => ExactMath::formatQuantity($next)]);
                DB::table('sales_order_packings')->insert([
                    'sales_order_id' => $orderId, 'sales_order_line_id' => $line->id, 'quantity' => ExactMath::formatQuantity($quantity),
                    'package_reference' => $packageReference ? trim($packageReference) : null, 'packed_by' => $actor->id, 'created_at' => now(),
                ]);
                $packed++;
            }
            if ($packed === 0) {
                throw new BusinessRuleException('Enter a quantity to pack for at least one line.', 'pack_quantity_required');
            }
            $this->audit->record($actor->id, 'SAL', 'sales_order_packed', 'sales_order', $orderId, ['lines' => $lines, 'package_reference' => $packageReference]);
        }, 3);
    }

    /** Proof of delivery after dispatch; it never changes stock or money (FR-SAL-06). */
    public function recordDelivery(User $actor, int $fulfillmentId, array $data): void
    {
        DB::transaction(function () use ($actor, $fulfillmentId, $data): void {
            $fulfillment = DB::table('sales_fulfillments')->where('id', $fulfillmentId)->lockForUpdate()->first();
            if ($fulfillment === null || $fulfillment->delivery_status !== 'dispatched') {
                throw new BusinessRuleException('Delivery can only be recorded once for a dispatched fulfilment.', 'delivery_already_recorded');
            }
            $status = $data['outcome'] === 'failed' ? 'failed' : 'delivered';
            if ($status === 'delivered' && trim((string) ($data['received_by_name'] ?? '')) === '') {
                throw new BusinessRuleException('Record who received the goods.', 'delivery_recipient_required');
            }
            DB::table('sales_fulfillments')->where('id', $fulfillmentId)->update([
                'delivery_status' => $status, 'delivered_at' => $data['delivered_at'] ?? now(),
                'received_by_name' => trim((string) ($data['received_by_name'] ?? '')) ?: null,
                'delivery_note' => trim((string) ($data['delivery_note'] ?? '')) ?: null,
                'delivery_recorded_by' => $actor->id, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SAL', $status === 'delivered' ? 'delivery_confirmed' : 'delivery_failed', 'sales_fulfillment', $fulfillmentId, [
                'received_by_name' => $data['received_by_name'] ?? null,
            ]);
        }, 3);
    }

    public function confirmOrder(User $actor, int $orderId): array
    {
        return DB::transaction(function () use ($actor, $orderId): array {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || $order->status !== 'draft') {
                throw new BusinessRuleException('Only a draft sales order can be confirmed.', 'sales_order_not_draft');
            }
            $number = ($this->numbers)((int) $order->location_id, 'SO');
            $reserved = [];
            foreach (DB::table('sales_order_lines')->where('sales_order_id', $orderId)->orderBy('line_number')->lockForUpdate()->get() as $line) {
                $requested = ExactMath::parseQuantity((string) $line->ordered_quantity);
                $quantity = $this->inventory->reserve($actor, (int) $order->location_id, (int) $line->item_variant_id, (int) $line->id, $requested);
                DB::table('sales_order_lines')->where('id', $line->id)->update([
                    'reserved_quantity' => ExactMath::formatQuantity($quantity),
                ]);
                $reserved[] = ['line_id' => $line->id, 'reserved' => ExactMath::formatQuantity($quantity), 'shortage' => ExactMath::formatQuantity($requested - $quantity)];
            }
            DB::table('sales_orders')->where('id', $orderId)->update([
                'number' => $number, 'status' => 'confirmed', 'confirmed_by' => $actor->id,
                'confirmed_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'SAL', 'sales_order_confirmed', 'sales_order', $orderId, ['number' => $number, 'reservations' => $reserved]);

            return ['number' => $number, 'reservations' => $reserved];
        }, 3);
    }

    public function invoiceOrder(User $actor, int $orderId, array $quantities, string $postingKey): int
    {
        return DB::transaction(function () use ($actor, $orderId, $quantities, $postingKey): int {
            $existing = DB::table('sales_invoices')->where('posting_key', $postingKey)->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || ! in_array($order->status, ['confirmed', 'partially_fulfilled'], true)) {
                throw new BusinessRuleException('The sales order cannot be invoiced in its current state.', 'sales_order_not_invoiceable');
            }
            $lines = DB::table('sales_order_lines')->where('sales_order_id', $orderId)->orderBy('line_number')->lockForUpdate()->get()->keyBy('id');
            $invoiceLines = [];
            foreach ($quantities as $requested) {
                $line = $lines->get((int) $requested['sales_order_line_id']);
                if ($line === null) {
                    throw new BusinessRuleException('The invoice line does not belong to this order.', 'invalid_sales_order_line');
                }
                $quantity = ExactMath::parseQuantity((string) $requested['quantity']);
                $ordered = ExactMath::parseQuantity((string) $line->ordered_quantity);
                $invoiced = ExactMath::parseQuantity((string) $line->invoiced_quantity);
                $cancelled = ExactMath::parseQuantity((string) $line->cancelled_quantity);
                if ($quantity < 1 || $invoiced + $quantity > $ordered - $cancelled) {
                    throw new BusinessRuleException('Invoice quantity exceeds the valid order quantity.', 'invoice_quantity_exceeded');
                }
                $snapshot = json_decode((string) $line->pricing_snapshot, true, 512, JSON_THROW_ON_ERROR);
                $invoiceLines[] = $this->scaledLine($line, $snapshot, $quantity, $ordered, $invoiced + $quantity === $ordered);
            }
            $invoiceId = $this->insertInvoice($actor, [
                'posting_key' => $postingKey, 'sales_order_id' => $orderId, 'location_id' => $order->location_id,
                'customer_id' => $order->customer_id, 'currency' => $order->currency,
                'invoice_date' => now()->toDateString(), 'lines' => $invoiceLines,
            ]);
            foreach ($invoiceLines as $line) {
                $record = $lines->get($line['sales_order_line_id']);
                $next = ExactMath::parseQuantity((string) $record->invoiced_quantity) + $line['quantity_scaled'];
                DB::table('sales_order_lines')->where('id', $record->id)->update(['invoiced_quantity' => ExactMath::formatQuantity($next)]);
            }

            return $invoiceId;
        }, 3);
    }

    public function createDirectInvoice(User $actor, array $data, array $calculation): int
    {
        $lines = [];
        foreach ($calculation['lines'] as $line) {
            $variant = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.id', $line['item_variant_id'])->first(['variant.sku', 'item.name']);
            $lines[] = [
                'sales_order_line_id' => null, 'item_variant_id' => $line['item_variant_id'],
                'sku' => $variant->sku, 'description' => $variant->name,
                'quantity_scaled' => ExactMath::parseQuantity((string) $line['quantity']),
                'unit_price_minor' => $line['unit_price_minor'], 'base_minor' => $line['base_minor'],
                'discount_minor' => $line['line_discount_minor'] + $line['document_discount_minor'],
                'tax_minor' => $line['tax_minor'], 'total_minor' => $line['total_minor'], 'snapshot' => $line,
            ];
        }

        return $this->insertInvoice($actor, $data + [
            'currency' => $calculation['currency'], 'invoice_date' => $data['invoice_date'] ?? now()->toDateString(),
            'lines' => $lines, 'rounding_minor' => $calculation['rounding_adjustment_minor'],
        ]);
    }

    public function dispatch(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $existing = DB::table('sales_fulfillments')->where('posting_key', $data['posting_key'])->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $order = empty($data['sales_order_id']) ? null
                : DB::table('sales_orders')->where('id', $data['sales_order_id'])->lockForUpdate()->first();
            $invoice = empty($data['sales_invoice_id']) ? null
                : DB::table('sales_invoices')->where('id', $data['sales_invoice_id'])->lockForUpdate()->first();
            if ($invoice !== null) {
                $this->assertDispatchable($invoice);
            }
            $locationId = (int) ($data['location_id'] ?? $order?->location_id ?? $invoice?->location_id);
            $fulfillmentId = DB::table('sales_fulfillments')->insertGetId([
                'posting_key' => $data['posting_key'], 'number' => ($this->numbers)($locationId, 'DSP'),
                'sales_order_id' => $order?->id, 'sales_invoice_id' => $invoice?->id, 'location_id' => $locationId,
                'status' => 'dispatched', 'dispatch_date' => $data['dispatch_date'] ?? now()->toDateString(),
                'recipient' => $data['recipient'] ?? null, 'carrier_reference' => $data['carrier_reference'] ?? null,
                'delivery_evidence' => $data['delivery_evidence'] ?? null, 'posted_by' => $actor->id,
                'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $submitted) {
                $orderLine = empty($submitted['sales_order_line_id']) ? null
                    : DB::table('sales_order_lines')->where('id', $submitted['sales_order_line_id'])->lockForUpdate()->first();
                $invoiceLine = empty($submitted['sales_invoice_line_id']) ? null
                    : DB::table('sales_invoice_lines')->where('id', $submitted['sales_invoice_line_id'])->lockForUpdate()->first();
                $variantId = (int) ($submitted['item_variant_id'] ?? $orderLine?->item_variant_id ?? $invoiceLine?->item_variant_id);
                $quantity = ExactMath::parseQuantity((string) $submitted['quantity']);
                if ($quantity < 1 || ($orderLine === null && $invoiceLine === null)) {
                    throw new BusinessRuleException('Each dispatch line must reference an order or invoice line.', 'invalid_dispatch_line');
                }
                if ($invoiceLine !== null && $invoice === null) {
                    $this->assertDispatchable(DB::table('sales_invoices')->where('id', $invoiceLine->sales_invoice_id)->lockForUpdate()->first());
                }
                if ($invoiceLine !== null) {
                    $alreadyDispatched = DB::table('sales_fulfillment_lines')->where('sales_invoice_line_id', $invoiceLine->id)->pluck('quantity')
                        ->sum(fn ($value): int => ExactMath::parseQuantity((string) $value));
                    if (($invoice !== null && (int) $invoiceLine->sales_invoice_id !== (int) $invoice->id)
                        || ($orderLine !== null && (int) $invoiceLine->sales_order_line_id !== (int) $orderLine->id)
                        || $alreadyDispatched + $quantity > ExactMath::parseQuantity((string) $invoiceLine->quantity)) {
                        throw new BusinessRuleException('Dispatch quantity exceeds what remains on the invoice line.', 'dispatch_quantity_exceeded');
                    }
                }
                if ($orderLine !== null) {
                    $ordered = ExactMath::parseQuantity((string) $orderLine->ordered_quantity);
                    $dispatched = ExactMath::parseQuantity((string) $orderLine->dispatched_quantity);
                    $cancelled = ExactMath::parseQuantity((string) $orderLine->cancelled_quantity);
                    if ($dispatched + $quantity > $ordered - $cancelled) {
                        throw new BusinessRuleException('Dispatch quantity exceeds the valid order quantity.', 'dispatch_quantity_exceeded');
                    }
                }
                $lineId = DB::table('sales_fulfillment_lines')->insertGetId([
                    'sales_fulfillment_id' => $fulfillmentId, 'sales_order_line_id' => $orderLine?->id,
                    'sales_invoice_line_id' => $invoiceLine?->id, 'item_variant_id' => $variantId,
                    'quantity' => ExactMath::formatQuantity($quantity),
                    'serial_holding_ids' => empty($submitted['serial_holding_ids']) ? null : json_encode(array_values($submitted['serial_holding_ids']), JSON_THROW_ON_ERROR),
                ]);
                $this->inventory->dispatch($actor, $lineId, $locationId, $variantId, $quantity, $submitted['serial_holding_ids'] ?? [], $orderLine?->id);
                $this->costing->consume($actor, $lineId, $locationId, $variantId, $quantity, $data['dispatch_date'] ?? now()->toDateString());
                if ($orderLine !== null) {
                    $next = ExactMath::parseQuantity((string) $orderLine->dispatched_quantity) + $quantity;
                    $packed = max(0, ExactMath::parseQuantity((string) $orderLine->packed_quantity) - $quantity);
                    DB::table('sales_order_lines')->where('id', $orderLine->id)->update([
                        'dispatched_quantity' => ExactMath::formatQuantity($next), 'packed_quantity' => ExactMath::formatQuantity($packed),
                    ]);
                }
            }
            if ($order !== null) {
                $this->refreshOrderStatus((int) $order->id);
            }
            $this->audit->record($actor->id, 'SAL', 'sales_dispatched', 'sales_fulfillment', $fulfillmentId);

            return $fulfillmentId;
        }, 3);
    }

    /**
     * Why a posted invoice cannot be voided, or null when it can (FR-RET-10). A void is only for
     * an invoice nothing depends on yet; otherwise the dependent effect is corrected first.
     *
     * @return array{code:string,message:string}|null
     */
    public function voidBlocker(object $invoice): ?array
    {
        if ($invoice->status !== 'posted') {
            return ['code' => 'invoice_not_voidable', 'message' => 'Only a posted invoice can be voided.'];
        }
        $lineIds = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice->id)->pluck('id');
        $shippedOnInvoice = DB::table('sales_fulfillments')->where('sales_invoice_id', $invoice->id)->exists()
            || DB::table('sales_fulfillment_lines')->whereIn('sales_invoice_line_id', $lineIds)->exists();
        if ($shippedOnInvoice || $this->voidLeavesDispatchUninvoiced((int) $invoice->id)) {
            return ['code' => 'invoice_void_dispatched',
                'message' => 'Goods on this invoice were already dispatched, so it cannot be voided. Create a customer return for the goods instead.'];
        }
        if (DB::table('customer_returns')->where('sales_invoice_id', $invoice->id)->where('status', '!=', 'cancelled')->exists()
            || DB::table('credit_notes')->where('sales_invoice_id', $invoice->id)->exists()) {
            return ['code' => 'invoice_void_credited',
                'message' => 'This invoice has a return or credit note. It is corrected by credit, not voided: credit the remaining amount instead.'];
        }
        $applied = $invoice->receivable_entry_id !== null && DB::table('customer_receivable_allocations')
            ->where('debit_entry_id', $invoice->receivable_entry_id)->whereNull('reversed_at')->exists();
        if ($applied || DB::table('sales_invoice_tenders')->where('sales_invoice_id', $invoice->id)->exists()) {
            return ['code' => 'invoice_void_paid',
                'message' => 'Money is applied to this invoice. Unapply or reverse the payments and credits on it first, then void it.'];
        }

        return null;
    }

    public function voidInvoice(User $actor, int $invoiceId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('Give a reason for the void.', 'void_reason_required');
        }
        DB::transaction(function () use ($actor, $invoiceId, $reason): void {
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            if ($invoice === null) {
                throw new BusinessRuleException('Only a posted invoice can be voided.', 'invoice_not_voidable');
            }
            if ($invoice->sales_order_id !== null) {
                DB::table('sales_orders')->where('id', $invoice->sales_order_id)->lockForUpdate()->first();
            }
            if (($blocker = $this->voidBlocker($invoice)) !== null) {
                throw new BusinessRuleException($blocker['message'], $blocker['code']);
            }
            $this->periods->assertOpen((string) $invoice->invoice_date);
            $today = now()->toDateString();
            $this->periods->assertOpen($today);

            if ($invoice->receivable_entry_id !== null) {
                $correction = $this->ledger->recordReceivable($actor, (int) $invoice->customer_id, [
                    'kind' => 'correction', 'direction' => 'credit', 'document_number' => $invoice->number,
                    'source_type' => 'sales_invoice_void', 'source_id' => $invoice->id, 'effective_date' => $today,
                    'currency' => $invoice->currency, 'amount_minor' => $invoice->total_minor,
                ]);
                $this->ledger->allocateReceivable($actor, (int) $invoice->receivable_entry_id, $correction, (int) $invoice->total_minor, $today);
            }
            foreach (DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->whereNotNull('sales_order_line_id')->get() as $line) {
                $orderLine = DB::table('sales_order_lines')->where('id', $line->sales_order_line_id)->lockForUpdate()->first();
                $remaining = ExactMath::parseQuantity((string) $orderLine->invoiced_quantity) - ExactMath::parseQuantity((string) $line->quantity);
                DB::table('sales_order_lines')->where('id', $orderLine->id)->update(['invoiced_quantity' => ExactMath::formatQuantity(max(0, $remaining))]);
            }
            DB::table('sales_invoices')->where('id', $invoiceId)->update([
                'status' => 'voided', 'voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => trim($reason), 'updated_at' => now(),
            ]);
            if ($invoice->sales_order_id !== null) {
                $this->refreshOrderStatus((int) $invoice->sales_order_id);
            }
            $this->audit->record($actor->id, 'SAL', 'sales_invoice_voided', 'sales_invoice', $invoiceId, [
                'number' => $invoice->number, 'total_minor' => (int) $invoice->total_minor, 'reason' => trim($reason),
            ]);
        }, 3);
    }

    /** True when an order line was dispatched beyond what would stay invoiced after this void. */
    private function voidLeavesDispatchUninvoiced(int $invoiceId): bool
    {
        foreach (DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->whereNotNull('sales_order_line_id')->get() as $line) {
            $orderLine = DB::table('sales_order_lines')->where('id', $line->sales_order_line_id)->first();
            $stillInvoiced = ExactMath::parseQuantity((string) $orderLine->invoiced_quantity) - ExactMath::parseQuantity((string) $line->quantity);
            if (ExactMath::parseQuantity((string) $orderLine->dispatched_quantity) > $stillInvoiced) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cancels only quantity that is neither dispatched nor invoiced (FR-SAL-07). Invoiced but
     * undispatched quantity stays open for dispatch; reservations beyond what remains are released.
     */
    public function cancelOutstanding(User $actor, int $orderId, string $reason): void
    {
        DB::transaction(function () use ($actor, $orderId, $reason): void {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || ! in_array($order->status, ['draft', 'confirmed', 'partially_fulfilled'], true)) {
                throw new BusinessRuleException('This order has no cancellable outstanding quantity.', 'sales_order_not_cancellable');
            }
            if (trim($reason) === '') {
                throw new BusinessRuleException('Give a reason for the cancellation.', 'cancellation_reason_required');
            }
            $changes = [];
            foreach (DB::table('sales_order_lines')->where('sales_order_id', $orderId)->lockForUpdate()->get() as $line) {
                $ordered = ExactMath::parseQuantity((string) $line->ordered_quantity);
                $committed = max(ExactMath::parseQuantity((string) $line->dispatched_quantity), ExactMath::parseQuantity((string) $line->invoiced_quantity));
                $cancelled = max(0, $ordered - $committed);
                $previous = ExactMath::parseQuantity((string) $line->cancelled_quantity);
                $stillOpen = max(0, $ordered - $cancelled - ExactMath::parseQuantity((string) $line->dispatched_quantity));
                DB::table('sales_order_lines')->where('id', $line->id)->update([
                    'cancelled_quantity' => ExactMath::formatQuantity($cancelled),
                    'packed_quantity' => ExactMath::formatQuantity(min(ExactMath::parseQuantity((string) $line->packed_quantity), $stillOpen)),
                ]);
                $this->inventory->releaseReservation((int) $line->id, max(0, $this->inventory->remainingReservation((int) $line->id) - $stillOpen));
                $changes[] = ['line_id' => (int) $line->id, 'cancelled' => ExactMath::formatQuantity($cancelled - $previous)];
            }
            DB::table('sales_orders')->where('id', $orderId)->update([
                'cancellation_reason' => trim($reason), 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'updated_at' => now(),
            ]);
            $this->refreshOrderStatus($orderId);
            $this->audit->record($actor->id, 'SAL', 'sales_order_cancelled', 'sales_order', $orderId, ['reason' => trim($reason), 'lines' => $changes]);
        }, 3);
    }

    public function calculate(array $data): array
    {
        $date = $data['effective_date'] ?? $data['order_date'] ?? now()->toDateString();
        $priceLists = empty($data['customer_id']) ? [] : DB::table('customer_price_list_assignments')
            ->where('customer_id', $data['customer_id'])->where('active', true)->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->pluck('price_list_id')->map(fn ($id): int => (int) $id)->all();
        $lines = $data['lines'];
        foreach ($lines as &$line) {
            $line['eligible_price_list_ids'] = $priceLists;
        }
        unset($line);

        return $this->pricing->calculate([
            'currency' => $data['currency'] ?? null, 'effective_date' => $date, 'lines' => $lines,
            'document_discount' => $data['document_discount'] ?? null,
            'document_charges' => $data['document_charges'] ?? [],
            'allow_override' => (bool) ($data['allow_override'] ?? false),
            'allow_discount' => (bool) ($data['allow_discount'] ?? false),
            'allow_charge' => (bool) ($data['allow_charge'] ?? false),
        ]);
    }

    private function insertOrderLines(int $orderId, array $calculation): void
    {
        foreach ($calculation['lines'] as $position => $line) {
            $variant = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.id', $line['item_variant_id'])->first(['variant.sku', 'item.name']);
            DB::table('sales_order_lines')->insert([
                'sales_order_id' => $orderId, 'line_number' => $position + 1,
                'item_variant_id' => $line['item_variant_id'], 'description' => $variant->name,
                'ordered_quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price_minor'],
                'line_total_minor' => $line['total_minor'], 'pricing_snapshot' => json_encode($line, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function insertInvoice(User $actor, array $data): int
    {
        $existing = DB::table('sales_invoices')->where('posting_key', $data['posting_key'])->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }
        $subtotal = array_sum(array_column($data['lines'], 'base_minor'));
        $discount = array_sum(array_column($data['lines'], 'discount_minor'));
        $tax = array_sum(array_column($data['lines'], 'tax_minor'));
        $rounding = (int) ($data['rounding_minor'] ?? 0);
        $total = array_sum(array_column($data['lines'], 'total_minor')) + $rounding;
        $number = ($this->numbers)((int) $data['location_id'], 'INV');
        $dueDate = $data['due_date'] ?? $this->customerDueDate($data['customer_id'] ?? null, $data['invoice_date']);
        $id = DB::table('sales_invoices')->insertGetId([
            'posting_key' => $data['posting_key'], 'number' => $number,
            'sales_order_id' => $data['sales_order_id'] ?? null, 'location_id' => $data['location_id'],
            'register_id' => $data['register_id'] ?? null, 'customer_id' => $data['customer_id'] ?? null,
            'status' => 'posted', 'invoice_date' => $data['invoice_date'], 'due_date' => $dueDate,
            'currency' => $data['currency'], 'subtotal_minor' => $subtotal, 'discount_minor' => $discount,
            'tax_minor' => $tax, 'rounding_minor' => $rounding, 'total_minor' => $total,
            'posted_by' => $actor->id, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($data['lines'] as $position => $line) {
            DB::table('sales_invoice_lines')->insert([
                'sales_invoice_id' => $id, 'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
                'line_number' => $position + 1, 'item_variant_id' => $line['item_variant_id'], 'sku' => $line['sku'],
                'description' => $line['description'], 'quantity' => ExactMath::formatQuantity($line['quantity_scaled']),
                'unit_price_minor' => $line['unit_price_minor'], 'base_minor' => $line['base_minor'],
                'discount_minor' => $line['discount_minor'], 'tax_minor' => $line['tax_minor'],
                'total_minor' => $line['total_minor'], 'pricing_snapshot' => json_encode($line['snapshot'], JSON_THROW_ON_ERROR),
            ]);
        }
        if (! empty($data['customer_id'])) {
            $entry = $this->ledger->recordReceivable($actor, (int) $data['customer_id'], [
                'kind' => 'invoice', 'direction' => 'debit', 'document_number' => $number,
                'source_type' => 'sales_invoice', 'source_id' => $id, 'effective_date' => $data['invoice_date'],
                'due_date' => $dueDate, 'currency' => $data['currency'], 'amount_minor' => $total,
            ]);
            DB::table('sales_invoices')->where('id', $id)->update(['receivable_entry_id' => $entry]);
        }
        $this->audit->record($actor->id, 'SAL', 'sales_invoice_posted', 'sales_invoice', $id, ['number' => $number, 'total_minor' => $total]);

        return $id;
    }

    /**
     * Scales the order-line snapshot to the invoiced quantity. The invoice that completes the
     * ordered quantity takes the remainder, so the sum of partial invoices equals the order line.
     */
    private function scaledLine(object $line, array $snapshot, int $quantity, int $ordered, bool $final = false): array
    {
        $variant = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.id', $line->item_variant_id)->first(['variant.sku', 'item.name']);
        if ($final) {
            $previous = DB::table('sales_invoice_lines as line')->join('sales_invoices as invoice', 'invoice.id', '=', 'line.sales_invoice_id')
                ->where('line.sales_order_line_id', $line->id)->where('invoice.status', 'posted')
                ->selectRaw('COALESCE(SUM(line.base_minor),0) as base, COALESCE(SUM(line.discount_minor),0) as discount, COALESCE(SUM(line.tax_minor),0) as tax')->first();
            $base = (int) $snapshot['base_minor'] - (int) $previous->base;
            $discount = (int) $snapshot['line_discount_minor'] + (int) $snapshot['document_discount_minor'] - (int) $previous->discount;
            $tax = (int) $snapshot['tax_minor'] - (int) $previous->tax;
        } else {
            $scale = fn (int $amount): int => ExactMath::multiplyDivideHalfUp($amount, $quantity, $ordered);
            $base = $scale((int) $snapshot['base_minor']);
            $discount = $scale((int) $snapshot['line_discount_minor'] + (int) $snapshot['document_discount_minor']);
            $tax = $scale((int) $snapshot['tax_minor']);
        }

        return [
            'sales_order_line_id' => $line->id, 'item_variant_id' => $line->item_variant_id,
            'sku' => $variant->sku, 'description' => $variant->name, 'quantity_scaled' => $quantity,
            'unit_price_minor' => $line->unit_price_minor, 'base_minor' => $base, 'discount_minor' => $discount,
            'tax_minor' => $tax, 'total_minor' => $base - $discount + $tax, 'snapshot' => $snapshot,
        ];
    }

    /** Quantity still to be dispatched: ordered less cancelled and dispatched. */
    private function outstanding(object $line): int
    {
        return max(0, ExactMath::parseQuantity((string) $line->ordered_quantity)
            - ExactMath::parseQuantity((string) $line->cancelled_quantity)
            - ExactMath::parseQuantity((string) $line->dispatched_quantity));
    }

    private function orderScope(array $data): array
    {
        $customer = DB::table('customers')->where('id', $data['customer_id'])->where('active', true)->lockForUpdate()->first();
        $location = DB::table('locations')->where('id', $data['location_id'])->where('active', true)->lockForUpdate()->first();
        if ($customer === null || $location === null) {
            throw new BusinessRuleException('Choose an active customer and location.', 'invalid_sales_order_scope');
        }
        $address = null;
        if (! empty($data['shipping_address_id'])) {
            $address = DB::table('party_addresses')->where('id', $data['shipping_address_id'])
                ->where('party_id', $customer->party_id)->where('active', true)->first();
            if ($address === null) {
                throw new BusinessRuleException('Choose an active address of this customer.', 'invalid_shipping_address');
            }
        }

        return [$customer, $location, $address];
    }

    private function orderHeader(array $data, array $calculation, ?object $address): array
    {
        return [
            'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null,
            'currency' => $calculation['currency'], 'customer_reference' => $data['customer_reference'] ?? null,
            'delivery_details' => $data['delivery_details'] ?? null, 'total_minor' => $calculation['payable_minor'],
            'shipping_address_id' => $address?->id,
            'shipping_address_snapshot' => $address === null ? null : json_encode(array_intersect_key((array) $address, array_flip([
                'label', 'line_1', 'line_2', 'city', 'region', 'postal_code', 'country_code',
            ])), JSON_THROW_ON_ERROR),
            'collect_on_delivery' => (bool) ($data['collect_on_delivery'] ?? false), 'updated_at' => now(),
        ];
    }

    private function customerDueDate(?int $customerId, string $date): ?string
    {
        if ($customerId === null) {
            return null;
        }
        $days = DB::table('customer_credit_policies')->where('customer_id', $customerId)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->value('due_period_days');

        return CarbonImmutable::parse($date)->addDays((int) ($days ?? 0))->toDateString();
    }

    /** Goods never leave against a voided invoice or one already fully credited (FR-RET-10). */
    private function assertDispatchable(object $invoice): void
    {
        $credited = (int) DB::table('credit_notes')->where('sales_invoice_id', $invoice->id)->where('status', 'posted')->sum('amount_minor');
        if ($invoice->status !== 'posted' || $credited >= (int) $invoice->total_minor) {
            throw new BusinessRuleException("Invoice {$invoice->number} is ".($invoice->status !== 'posted' ? 'voided' : 'fully credited')
                .'; nothing can be dispatched against it.', 'invoice_not_dispatchable');
        }
    }

    private function refreshOrderStatus(int $orderId): void
    {
        $lines = DB::table('sales_order_lines')->where('sales_order_id', $orderId)->get();
        $complete = $lines->every(fn ($line): bool => ExactMath::parseQuantity((string) $line->dispatched_quantity)
            + ExactMath::parseQuantity((string) $line->cancelled_quantity)
            >= ExactMath::parseQuantity((string) $line->ordered_quantity));
        $any = $lines->contains(fn ($line): bool => ExactMath::parseQuantity((string) $line->dispatched_quantity) > 0);
        $status = $complete ? ($any ? 'fulfilled' : 'cancelled') : ($any ? 'partially_fulfilled' : 'confirmed');
        if (! $complete && DB::table('sales_orders')->where('id', $orderId)->value('status') === 'draft') {
            $status = 'draft';
        }
        DB::table('sales_orders')->where('id', $orderId)->update(['status' => $status, 'updated_at' => now()]);
    }
}
