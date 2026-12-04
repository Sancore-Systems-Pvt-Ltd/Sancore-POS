<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StockCountService
{
    public function __construct(
        private readonly InventoryLedger $inventory,
        private readonly FifoCosting $costing,
        private readonly AllocateSalesNumber $numbers,
        private readonly OperationsAudit $audit,
    ) {}

    public function create(User $actor, int $locationId, array $variantIds = []): int
    {
        return DB::transaction(function () use ($actor, $locationId, $variantIds): int {
            $location = DB::table('locations')->where('id', $locationId)->where('active', true)->lockForUpdate()->first();
            if ($location === null) {
                throw new BusinessRuleException('Choose an active stock-count location.', 'invalid_stock_count_location');
            }
            $ids = $variantIds === []
                ? DB::table('item_variants')->where('active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all()
                : array_values(array_unique(array_map('intval', $variantIds)));
            $id = DB::table('stock_counts')->insertGetId([
                'number' => ($this->numbers)($locationId, 'CNT'), 'location_id' => $locationId,
                'status' => 'draft', 'snapshot_at' => now(), 'created_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($ids as $variantId) {
                foreach (['sellable', 'quarantined', 'damaged'] as $condition) {
                    $book = $this->inventory->balance($locationId, $variantId, $condition);
                    if ($book < 1 && $condition !== 'sellable') {
                        continue;
                    }
                    DB::table('stock_count_lines')->insert([
                        'stock_count_id' => $id, 'item_variant_id' => $variantId, 'condition' => $condition,
                        'book_quantity' => ExactMath::formatQuantity($book),
                    ]);
                }
            }
            $this->audit->record($actor->id, 'INV', 'stock_count_created', 'stock_count', $id, ['location_id' => $locationId]);

            return $id;
        }, 3);
    }

    public function enterCounts(User $actor, int $countId, array $lines): void
    {
        DB::transaction(function () use ($actor, $countId, $lines): void {
            $count = DB::table('stock_counts')->where('id', $countId)->where('status', 'draft')->lockForUpdate()->first();
            if ($count === null) {
                throw new BusinessRuleException('Only a draft stock count can be entered.', 'stock_count_not_draft');
            }
            foreach ($lines as $submitted) {
                $line = DB::table('stock_count_lines')->where('id', $submitted['stock_count_line_id'])
                    ->where('stock_count_id', $countId)->lockForUpdate()->first();
                $counted = ExactMath::parseQuantity((string) $submitted['counted_quantity']);
                if ($line === null) {
                    throw new BusinessRuleException('A count line does not belong to this stock count.', 'invalid_stock_count_line');
                }
                DB::table('stock_count_lines')->where('id', $line->id)->update([
                    'counted_quantity' => ExactMath::formatQuantity($counted), 'reason' => trim((string) ($submitted['reason'] ?? '')) ?: null,
                ]);
            }
            $this->audit->record($actor->id, 'INV', 'stock_count_entered', 'stock_count', $countId);
        }, 3);
    }

    public function approve(User $actor, int $countId): void
    {
        DB::transaction(function () use ($actor, $countId): void {
            $count = DB::table('stock_counts')->where('id', $countId)->where('status', 'draft')->lockForUpdate()->first();
            if ($count === null) {
                throw new BusinessRuleException('Only a completed draft count can be approved.', 'stock_count_not_approvable');
            }
            $lines = DB::table('stock_count_lines')->where('stock_count_id', $countId)->lockForUpdate()->get();
            if ($lines->contains(fn ($line): bool => $line->counted_quantity === null)) {
                throw new BusinessRuleException('Enter every stock-count quantity before approval.', 'stock_count_incomplete');
            }
            foreach ($lines as $line) {
                $later = (int) round(((float) DB::table('stock_movements')->where('location_id', $count->location_id)
                    ->where('item_variant_id', $line->item_variant_id)->where('condition', $line->condition)
                    ->where('created_at', '>', $count->snapshot_at)->sum('quantity')) * ExactMath::QUANTITY_SCALE);
                $expectedNow = ExactMath::parseQuantity((string) $line->book_quantity) + $later;
                $counted = ExactMath::parseQuantity((string) $line->counted_quantity);
                $difference = $counted - $expectedNow;
                if ($difference !== 0 && trim((string) $line->reason) === '') {
                    throw new BusinessRuleException('Explain each stock-count difference before approval.', 'stock_count_reason_required');
                }
                DB::table('stock_count_lines')->where('id', $line->id)->update([
                    'movement_after_snapshot' => $this->signedQuantity($later),
                    'difference_quantity' => $this->signedQuantity($difference),
                ]);
            }
            DB::table('stock_counts')->where('id', $countId)->update([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'INV', 'stock_count_approved', 'stock_count', $countId);
        }, 3);
    }

    public function post(User $actor, int $countId, array $unitCosts = []): void
    {
        DB::transaction(function () use ($actor, $countId, $unitCosts): void {
            $count = DB::table('stock_counts')->where('id', $countId)->where('status', 'approved')->lockForUpdate()->first();
            if ($count === null) {
                throw new BusinessRuleException('Only an approved stock count can be posted.', 'stock_count_not_postable');
            }
            foreach (DB::table('stock_count_lines')->where('stock_count_id', $countId)->lockForUpdate()->get() as $line) {
                $differenceText = (string) ($line->difference_quantity ?? '0');
                $negative = str_starts_with($differenceText, '-');
                $difference = ExactMath::parseQuantity(ltrim($differenceText, '-')) * ($negative ? -1 : 1);
                if ($difference === 0) {
                    continue;
                }
                if ($difference < 0 && $this->inventory->balance((int) $count->location_id, (int) $line->item_variant_id, (string) $line->condition) < abs($difference)) {
                    throw new BusinessRuleException('A later movement leaves insufficient stock for this count adjustment.', 'stock_adjustment_negative');
                }
                $unitCost = (int) ($unitCosts[$line->id] ?? DB::table('item_variants')->where('id', $line->item_variant_id)->value('purchase_price_minor') ?? 0);
                $adjustmentId = DB::table('stock_adjustments')->insertGetId([
                    'posting_key' => (string) Str::uuid(), 'number' => ($this->numbers)((int) $count->location_id, 'ADJ'),
                    'stock_count_line_id' => $line->id, 'location_id' => $count->location_id,
                    'item_variant_id' => $line->item_variant_id, 'condition' => $line->condition,
                    'quantity' => $this->signedQuantity($difference), 'reason' => $line->reason,
                    'approved_by' => $count->approved_by, 'posted_by' => $actor->id, 'posted_at' => now(),
                ]);
                DB::table('stock_movements')->insert([
                    'location_id' => $count->location_id, 'item_variant_id' => $line->item_variant_id,
                    'quantity' => $this->signedQuantity($difference), 'condition' => $line->condition,
                    'movement_kind' => 'stock_adjustment', 'source_type' => 'stock_adjustment',
                    'source_id' => $adjustmentId, 'source_line_id' => $adjustmentId,
                    'operator_id' => $actor->id, 'effective_date' => now()->toDateString(), 'created_at' => now(),
                ]);
                $value = $this->costing->postStockAdjustment(
                    $actor, $adjustmentId, (int) $count->location_id, (int) $line->item_variant_id,
                    $difference, $unitCost, now()->toDateString(),
                );
                DB::table('stock_adjustments')->where('id', $adjustmentId)->update(['value_minor' => $value]);
            }
            DB::table('stock_counts')->where('id', $countId)->update(['status' => 'posted', 'updated_at' => now()]);
            $this->audit->record($actor->id, 'INV', 'stock_count_posted', 'stock_count', $countId);
        }, 3);
    }

    private function signedQuantity(int $quantity): string
    {
        return ($quantity < 0 ? '-' : '').ExactMath::formatQuantity(abs($quantity));
    }
}
