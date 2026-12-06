<?php

namespace App\Domain\POS\Actions;

use App\Domain\Parties\Services\CustomerCreditGuard;
use App\Domain\Payments\Actions\CustomerPaymentService;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Actions\SalesService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PosService
{
    public function __construct(
        private readonly SalesService $sales,
        private readonly CustomerPaymentService $payments,
        private readonly CustomerCreditGuard $creditGuard,
        private readonly OperationsAudit $audit,
    ) {}

    public function hold(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $cartKey = $data['cart_key'] ?? (string) Str::uuid();
            $cart = DB::table('held_carts')->where('cart_key', $cartKey)->lockForUpdate()->first();
            if ($cart !== null && ((int) $cart->operator_id !== $actor->id || $cart->status === 'converted')) {
                throw new BusinessRuleException('This held cart cannot be changed.', 'held_cart_not_editable');
            }
            $cartId = $cart?->id ?? DB::table('held_carts')->insertGetId([
                'cart_key' => $cartKey, 'register_id' => $data['register_id'], 'operator_id' => $actor->id,
                'customer_id' => $data['customer_id'] ?? null, 'status' => 'held', 'held_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('held_cart_lines')->where('held_cart_id', $cartId)->delete();
            foreach ($data['lines'] as $line) {
                DB::table('held_cart_lines')->insert([
                    'held_cart_id' => $cartId, 'item_variant_id' => $line['item_variant_id'],
                    'quantity' => ExactMath::formatQuantity(ExactMath::parseQuantity((string) $line['quantity'])),
                    'price_request' => json_encode($line, JSON_THROW_ON_ERROR),
                    'serial_holding_ids' => empty($line['serial_holding_ids']) ? null : json_encode($line['serial_holding_ids'], JSON_THROW_ON_ERROR),
                ]);
            }
            DB::table('held_carts')->where('id', $cartId)->update([
                'customer_id' => $data['customer_id'] ?? null, 'status' => 'held', 'held_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'POS', 'cart_held', 'held_cart', (int) $cartId);

            return (int) $cartId;
        }, 3);
    }

    public function recall(User $actor, int $cartId): array
    {
        $cart = DB::table('held_carts')->where('id', $cartId)->where('operator_id', $actor->id)->where('status', 'held')->first();
        if ($cart === null) {
            throw new BusinessRuleException('Held cart not found.', 'held_cart_not_found');
        }
        $lines = DB::table('held_cart_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')->where('line.held_cart_id', $cartId)
            ->get(['line.*', 'variant.sku', 'variant.active', 'item.name'])->map(function ($line): array {
                $request = json_decode((string) $line->price_request, true, 512, JSON_THROW_ON_ERROR);

                return $request + [
                    'item_variant_id' => $line->item_variant_id, 'quantity' => $line->quantity,
                    'sku' => $line->sku, 'name' => $line->name, 'active' => (bool) $line->active,
                    'serial_holding_ids' => $line->serial_holding_ids === null ? [] : json_decode($line->serial_holding_ids, true, 512, JSON_THROW_ON_ERROR),
                ];
            })->all();
        $quote = $this->sales->calculate(['customer_id' => $cart->customer_id, 'lines' => $lines]);

        return ['cart' => $cart, 'lines' => $lines, 'quote' => $quote];
    }

    public function complete(User $actor, array $data): array
    {
        $requestHash = hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $data, $requestHash): array {
            $existing = DB::table('pos_completion_requests')->where('request_key', $data['request_key'])->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_hash, $requestHash)) {
                    throw new BusinessRuleException('This completion key was already used for different cart details.', 'pos_request_conflict');
                }

                return $this->result((int) $existing->invoice_id, (int) $existing->fulfillment_id, json_decode($existing->payment_ids, true, 512, JSON_THROW_ON_ERROR));
            }
            $register = DB::table('registers')->where('id', $data['register_id'])->where('active', true)->lockForUpdate()->first();
            $session = DB::table('cash_sessions')->where('id', $data['cash_session_id'])
                ->where('register_id', $data['register_id'])->where('cashier_id', $actor->id)
                ->where('status', 'open')->lockForUpdate()->first();
            if ($register === null || $session === null) {
                throw new BusinessRuleException('An open assigned register session is required to complete a sale.', 'pos_session_required');
            }
            $calculation = $this->sales->calculate($data + [
                'effective_date' => now()->toDateString(),
                'allow_override' => (bool) ($data['allow_override'] ?? false),
                'allow_discount' => (bool) ($data['allow_discount'] ?? false),
                'allow_charge' => (bool) ($data['allow_charge'] ?? false),
            ]);
            $tenderTotal = array_sum(array_map(fn (array $tender): int => (int) $tender['amount_minor'], $data['tenders'] ?? []));
            $creditMinor = (int) ($data['credit_minor'] ?? 0);
            if ($tenderTotal + $creditMinor !== (int) $calculation['payable_minor']) {
                throw new BusinessRuleException('Tender and credit amounts must equal the sale payable amount.', 'pos_tender_mismatch');
            }
            $dueDate = null;
            if ($creditMinor > 0) {
                if (empty($data['customer_id'])) {
                    throw new BusinessRuleException('A named customer is required for a credit sale.', 'named_customer_required');
                }
                $dueDate = $this->creditGuard->authorize((int) $data['customer_id'], $creditMinor, now()->toDateString())['due_date'];
            }
            $invoiceId = $this->sales->createDirectInvoice($actor, [
                'posting_key' => $data['request_key'], 'location_id' => $register->location_id,
                'register_id' => $register->id, 'customer_id' => $data['customer_id'] ?? null,
                'invoice_date' => now()->toDateString(), 'due_date' => $dueDate,
            ], $calculation);
            $invoiceLines = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->orderBy('line_number')->get();
            $dispatchLines = [];
            foreach ($invoiceLines as $position => $invoiceLine) {
                $submitted = $data['lines'][$position];
                $dispatchLines[] = [
                    'sales_invoice_line_id' => $invoiceLine->id, 'item_variant_id' => $invoiceLine->item_variant_id,
                    'quantity' => $invoiceLine->quantity, 'serial_holding_ids' => $submitted['serial_holding_ids'] ?? [],
                ];
            }
            $fulfillmentId = $this->sales->dispatch($actor, [
                'posting_key' => $data['request_key'], 'sales_invoice_id' => $invoiceId,
                'location_id' => $register->location_id, 'dispatch_date' => now()->toDateString(), 'lines' => $dispatchLines,
            ]);
            $paymentIds = [];
            foreach ($data['tenders'] ?? [] as $tenderData) {
                $tender = DB::table('tenders')->where('id', $tenderData['tender_id'])->where('active', true)->lockForUpdate()->first();
                $account = $tender?->payment_account_id === null ? null
                    : DB::table('payment_accounts')->where('id', $tender->payment_account_id)->where('active', true)->first();
                $amount = (int) $tenderData['amount_minor'];
                $tendered = (int) ($tenderData['tendered_minor'] ?? $amount);
                if ($tender === null || $account === null || $amount < 1 || $tendered < $amount
                    || ($tender->type !== 'cash' && $tendered !== $amount)
                    || ($tender->reference_required && trim((string) ($tenderData['external_reference'] ?? '')) === '')) {
                    throw new BusinessRuleException('A submitted tender is invalid or missing required evidence.', 'invalid_pos_tender');
                }
                $tenderRecord = DB::table('sales_invoice_tenders')->insertGetId([
                    'sales_invoice_id' => $invoiceId, 'tender_id' => $tender->id, 'payment_account_id' => $account->id,
                    'cash_session_id' => $tender->type === 'cash' ? $session->id : null,
                    'tendered_minor' => $tendered, 'received_minor' => $amount, 'change_minor' => $tendered - $amount,
                    'external_reference' => trim((string) ($tenderData['external_reference'] ?? '')) ?: null,
                    'recorded_by' => $actor->id, 'recorded_at' => now(),
                ]);
                if (! empty($data['customer_id'])) {
                    $paymentIds[] = $this->payments->record($actor, [
                        'posting_key' => (string) Str::uuid(), 'customer_id' => $data['customer_id'],
                        'tender_id' => $tender->id, 'register_id' => $register->id, 'cash_session_id' => $session->id,
                        'location_id' => $register->location_id, 'amount_minor' => $amount,
                        'external_reference' => $tenderData['external_reference'] ?? null,
                        'allocations' => [['invoice_id' => $invoiceId, 'amount_minor' => $amount]],
                    ]);
                } elseif ($tender->type === 'cash') {
                    DB::table('cash_movements')->insert([
                        'cash_session_id' => $session->id, 'direction' => 'in', 'category' => 'pos_sale',
                        'amount_minor' => $amount, 'source_type' => 'sales_invoice_tender', 'source_id' => $tenderRecord,
                        'reference' => DB::table('sales_invoices')->where('id', $invoiceId)->value('number'),
                        'operator_id' => $actor->id, 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            DB::table('pos_completion_requests')->insert([
                'request_key' => $data['request_key'], 'request_hash' => $requestHash,
                'invoice_id' => $invoiceId, 'fulfillment_id' => $fulfillmentId,
                'payment_ids' => json_encode($paymentIds, JSON_THROW_ON_ERROR), 'completed_at' => now(),
            ]);
            if (! empty($data['held_cart_id'])) {
                DB::table('held_carts')->where('id', $data['held_cart_id'])->where('operator_id', $actor->id)->update([
                    'status' => 'converted', 'converted_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit->record($actor->id, 'POS', 'counter_sale_completed', 'sales_invoice', $invoiceId, [
                'fulfillment_id' => $fulfillmentId, 'request_key' => $data['request_key'],
            ]);

            return $this->result($invoiceId, $fulfillmentId, $paymentIds);
        }, 3);
    }

    public function receipt(int $invoiceId): array
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();
        if ($invoice === null) {
            throw new BusinessRuleException('Receipt not found.', 'receipt_not_found');
        }

        return [
            'invoice' => $invoice,
            'lines' => DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoiceId)->orderBy('line_number')->get(),
            'tenders' => DB::table('sales_invoice_tenders as receipt')->join('tenders as tender', 'tender.id', '=', 'receipt.tender_id')
                ->where('receipt.sales_invoice_id', $invoiceId)->get(['receipt.*', 'tender.name', 'tender.type']),
        ];
    }

    private function result(int $invoiceId, int $fulfillmentId, array $paymentIds): array
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();

        return [
            'invoice_id' => $invoiceId, 'invoice_number' => $invoice->number,
            'fulfillment_id' => $fulfillmentId, 'payment_ids' => array_map('intval', $paymentIds),
            'total_minor' => (int) $invoice->total_minor,
        ];
    }

    private function canonical(array $data): array
    {
        unset($data['allow_override'], $data['allow_discount'], $data['allow_charge']);
        ksort($data);

        return $data;
    }
}
