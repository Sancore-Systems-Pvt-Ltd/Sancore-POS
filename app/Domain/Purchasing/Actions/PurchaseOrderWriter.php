<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Pricing\Services\TaxResolver;
use App\Domain\Purchasing\Enums\PurchaseOrderStatus;
use App\Domain\Purchasing\Services\AllocatePurchasingNumber;
use App\Domain\Purchasing\Services\PurchasingAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class PurchaseOrderWriter
{
    public function __construct(
        private readonly TaxResolver $taxes,
        private readonly AllocatePurchasingNumber $numbers,
        private readonly PurchasingAudit $audit,
    ) {}

    public function create(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            $location = DB::table('locations')->where('id', $data['destination_location_id'])->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw new BusinessRuleException('Choose an active supplier.', 'inactive_supplier');
            }
            if ($location === null || ! $location->active) {
                throw new BusinessRuleException('Choose an active destination location.', 'inactive_destination');
            }
            if (($data['expected_date'] ?? null) !== null && $data['expected_date'] < $data['order_date']) {
                throw new BusinessRuleException('Expected date cannot be before the order date.', 'invalid_expected_date');
            }
            if (($data['lines'] ?? []) === []) {
                throw new BusinessRuleException('A purchase order needs at least one line.', 'purchase_order_lines_required');
            }

            $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR';
            $orderId = DB::table('purchase_orders')->insertGetId([
                'supplier_id' => $supplier->id,
                'destination_location_id' => $location->id,
                'status' => PurchaseOrderStatus::Draft->value,
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'terms_days' => $data['terms_days'] ?? $supplier->payment_terms_days ?? 0,
                'terms' => $data['terms'] ?? null,
                'notes' => $data['notes'] ?? null,
                'currency' => $currency,
                'created_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $totals = ['subtotal' => 0, 'tax' => 0, 'total' => 0];
            foreach (array_values($data['lines']) as $position => $line) {
                $variant = DB::table('item_variants')->where('id', $line['item_variant_id'])->lockForUpdate()->first();
                if ($variant === null || ! $variant->active) {
                    throw new BusinessRuleException('Every order line must use an active item variant.', 'inactive_purchase_item');
                }
                $quantity = ExactMath::parseQuantity($line['quantity']);
                if ($quantity < 1) {
                    throw new BusinessRuleException('Ordered quantity must be greater than zero.', 'invalid_order_quantity');
                }
                $unitRate = (int) $line['unit_rate_minor'];
                $tax = $this->taxes->resolve($line['tax_profile_id'] ?? null, $variant->tax_code, $data['order_date'], null);
                $subtotal = ExactMath::multiplyDivideHalfUp($quantity, $unitRate, ExactMath::QUANTITY_SCALE);
                $taxMinor = ExactMath::multiplyDivideHalfUp($subtotal, $tax->rate_ppm, ExactMath::RATE_SCALE);
                $total = $subtotal + $taxMinor;
                DB::table('purchase_order_lines')->insert([
                    'purchase_order_id' => $orderId,
                    'item_variant_id' => $variant->id,
                    'line_number' => $position + 1,
                    'ordered_quantity' => ExactMath::formatQuantity($quantity),
                    'unit_rate_minor' => $unitRate,
                    'tax_profile_id' => $tax->profile_id,
                    'tax_rate_ppm' => $tax->rate_ppm,
                    'subtotal_minor' => $subtotal,
                    'tax_minor' => $taxMinor,
                    'total_minor' => $total,
                    'notes' => $line['notes'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $totals['subtotal'] += $subtotal;
                $totals['tax'] += $taxMinor;
                $totals['total'] += $total;
            }
            DB::table('purchase_orders')->where('id', $orderId)->update([
                'subtotal_minor' => $totals['subtotal'], 'tax_minor' => $totals['tax'],
                'total_minor' => $totals['total'], 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'purchase_order_created', 'purchase_order', $orderId, $totals);

            return $orderId;
        }, 3);
    }

    public function issue(User $actor, int $orderId): string
    {
        return DB::transaction(function () use ($actor, $orderId): string {
            $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if ($order->status !== PurchaseOrderStatus::Draft->value) {
                throw new BusinessRuleException('Only a draft purchase order can be issued.', 'purchase_order_not_draft');
            }
            $number = $this->numbers->allocate((int) $order->destination_location_id, 'PO');
            DB::table('purchase_orders')->where('id', $orderId)->update([
                'number' => $number, 'status' => PurchaseOrderStatus::Issued->value,
                'issued_by' => $actor->id, 'issued_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'purchase_order_issued', 'purchase_order', $orderId, ['number' => $number]);

            return $number;
        }, 3);
    }

    public function updateDraft(User $actor, int $orderId, array $data): void
    {
        DB::transaction(function () use ($actor, $orderId, $data): void {
            $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if ($order->status !== PurchaseOrderStatus::Draft->value) {
                throw new BusinessRuleException('Only a draft purchase order can be changed.', 'purchase_order_not_draft');
            }
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            $location = DB::table('locations')->where('id', $data['destination_location_id'])->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw new BusinessRuleException('Choose an active supplier.', 'inactive_supplier');
            }
            if ($location === null || ! $location->active) {
                throw new BusinessRuleException('Choose an active destination location.', 'inactive_destination');
            }
            if (($data['expected_date'] ?? null) !== null && $data['expected_date'] < $data['order_date']) {
                throw new BusinessRuleException('Expected date cannot be before the order date.', 'invalid_expected_date');
            }
            if (($data['lines'] ?? []) === []) {
                throw new BusinessRuleException('A purchase order needs at least one line.', 'purchase_order_lines_required');
            }
            DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)->delete();
            $totals = ['subtotal' => 0, 'tax' => 0, 'total' => 0];
            foreach (array_values($data['lines']) as $position => $line) {
                $variant = DB::table('item_variants')->where('id', $line['item_variant_id'])->lockForUpdate()->first();
                if ($variant === null || ! $variant->active) {
                    throw new BusinessRuleException('Every order line must use an active item variant.', 'inactive_purchase_item');
                }
                $quantity = ExactMath::parseQuantity($line['quantity']);
                if ($quantity < 1) {
                    throw new BusinessRuleException('Ordered quantity must be greater than zero.', 'invalid_order_quantity');
                }
                $unitRate = (int) $line['unit_rate_minor'];
                $tax = $this->taxes->resolve($line['tax_profile_id'] ?? null, $variant->tax_code, $data['order_date'], null);
                $subtotal = ExactMath::multiplyDivideHalfUp($quantity, $unitRate, ExactMath::QUANTITY_SCALE);
                $taxMinor = ExactMath::multiplyDivideHalfUp($subtotal, $tax->rate_ppm, ExactMath::RATE_SCALE);
                $total = $subtotal + $taxMinor;
                DB::table('purchase_order_lines')->insert([
                    'purchase_order_id' => $orderId, 'item_variant_id' => $variant->id, 'line_number' => $position + 1,
                    'ordered_quantity' => ExactMath::formatQuantity($quantity), 'unit_rate_minor' => $unitRate,
                    'tax_profile_id' => $tax->profile_id, 'tax_rate_ppm' => $tax->rate_ppm,
                    'subtotal_minor' => $subtotal, 'tax_minor' => $taxMinor, 'total_minor' => $total,
                    'notes' => $line['notes'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $totals['subtotal'] += $subtotal;
                $totals['tax'] += $taxMinor;
                $totals['total'] += $total;
            }
            DB::table('purchase_orders')->where('id', $orderId)->update([
                'supplier_id' => $supplier->id, 'destination_location_id' => $location->id,
                'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null,
                'terms_days' => $data['terms_days'] ?? $supplier->payment_terms_days ?? 0,
                'terms' => $data['terms'] ?? null, 'notes' => $data['notes'] ?? null,
                'subtotal_minor' => $totals['subtotal'], 'tax_minor' => $totals['tax'], 'total_minor' => $totals['total'],
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'purchase_order_updated', 'purchase_order', $orderId, $totals);
        }, 3);
    }

    public function cancelOutstanding(User $actor, int $orderId, string $reason): void
    {
        DB::transaction(function () use ($actor, $orderId, $reason): void {
            $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if (! in_array($order->status, ['issued', 'partially_received'], true)) {
                throw new BusinessRuleException('Only an open issued order can be cancelled.', 'purchase_order_not_open');
            }
            $lines = DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)->lockForUpdate()->get();
            foreach ($lines as $line) {
                $outstanding = max(0, ExactMath::parseQuantity((string) $line->ordered_quantity)
                    - ExactMath::parseQuantity((string) $line->received_quantity));
                DB::table('purchase_order_lines')->where('id', $line->id)->update([
                    'cancelled_quantity' => ExactMath::formatQuantity($outstanding), 'updated_at' => now(),
                ]);
            }
            $received = $lines->contains(fn ($line): bool => ExactMath::parseQuantity((string) $line->received_quantity) > 0);
            DB::table('purchase_orders')->where('id', $orderId)->update([
                'status' => $received ? PurchaseOrderStatus::Closed->value : PurchaseOrderStatus::Cancelled->value,
                'closed_by' => $actor->id, 'closed_at' => now(), 'closure_reason' => trim($reason), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'purchase_order_outstanding_cancelled', 'purchase_order', $orderId, ['reason' => trim($reason)]);
        }, 3);
    }
}
