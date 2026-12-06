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
                'status' => 'draft', 'snapshot_at' => now(), 'snapshot_movement_id' => DB::table('stock_movements')->max('id'),
                'created_by' => $actor->id,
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
                    'serial_resolution' => empty($submitted['serial_resolution']) ? null : json_encode(array_values($submitted['serial_resolution']), JSON_THROW_ON_ERROR),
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
                    ->when($count->snapshot_movement_id !== null,
                        fn ($query) => $query->where('id', '>', $count->snapshot_movement_id),
                        fn ($query) => $query->where('created_at', '>', $count->snapshot_at))
                    ->sum('quantity')) * ExactMath::QUANTITY_SCALE);
                $expectedNow = ExactMath::parseQuantity((string) $line->book_quantity) + $later;
                $counted = ExactMath::parseQuantity((string) $line->counted_quantity);
                $difference = $counted - $expectedNow;
                if ($difference !== 0 && trim((string) $line->reason) === '') {
                    throw new BusinessRuleException('Explain each stock-count difference before approval.', 'stock_count_reason_required');
                }
                $variant = DB::table('item_variants')->where('id', $line->item_variant_id)->first();
                if ($difference !== 0 && $variant?->tracking_mode === 'serialized') {
                    $this->validateSerialResolution($count, $line, $difference);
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

    public function post(User $actor, int $countId, array $unitCosts = [], ?string $postingKey = null): void
    {
        DB::transaction(function () use ($actor, $countId, $unitCosts, $postingKey): void {
            $count = DB::table('stock_counts')->where('id', $countId)->lockForUpdate()->first();
            if ($count?->status === 'posted') {
                // Retry-safe for the request that posted it; any other repeat is refused.
                if ($postingKey !== null && $count->posting_key !== null && hash_equals((string) $count->posting_key, $postingKey)) {
                    return;
                }
                throw new BusinessRuleException('This stock count has already been posted.', 'stock_count_already_posted');
            }
            if ($count === null || $count->status !== 'approved') {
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
                if (DB::table('item_variants')->where('id', $line->item_variant_id)->value('tracking_mode') === 'serialized') {
                    $this->validateSerialResolution($count, $line, $difference);
                }
                $before = $this->inventory->balance((int) $count->location_id, (int) $line->item_variant_id, (string) $line->condition);
                $after = $before + $difference;
                $unitCost = (int) ($unitCosts[$line->id] ?? DB::table('item_variants')->where('id', $line->item_variant_id)->value('purchase_price_minor') ?? 0);
                $adjustmentId = DB::table('stock_adjustments')->insertGetId([
                    'posting_key' => (string) Str::uuid(), 'number' => ($this->numbers)((int) $count->location_id, 'ADJ'),
                    'stock_count_line_id' => $line->id, 'location_id' => $count->location_id,
                    'item_variant_id' => $line->item_variant_id, 'condition' => $line->condition,
                    'quantity' => $this->signedQuantity($difference), 'reason' => $line->reason,
                    'before_quantity' => ExactMath::formatQuantity($before), 'after_quantity' => ExactMath::formatQuantity($after),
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
                $this->postSerialResolution($actor, $count, $line, $difference, $adjustmentId);
            }
            DB::table('stock_counts')->where('id', $countId)->update(['status' => 'posted', 'posting_key' => $postingKey, 'updated_at' => now()]);
            $this->audit->record($actor->id, 'INV', 'stock_count_posted', 'stock_count', $countId);
        }, 3);
    }

    private function validateSerialResolution(object $count, object $line, int $difference): void
    {
        if ($difference % ExactMath::QUANTITY_SCALE !== 0) {
            throw new BusinessRuleException('Serialized count differences must be whole units.', 'serialized_count_whole_units');
        }
        $resolution = json_decode($line->serial_resolution ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        $units = intdiv(abs($difference), ExactMath::QUANTITY_SCALE);
        if (count($resolution) !== $units || count(array_unique(array_map('strval', $resolution))) !== $units) {
            throw new BusinessRuleException('Resolve every serialized count difference with one unique serial per unit.', 'serialized_count_unresolved');
        }
        if ($difference > 0) {
            foreach ($resolution as $serial) {
                $normalized = mb_strtolower(trim((string) $serial));
                if ($normalized === '' || DB::table('stock_serial_holdings')->where('active_lookup_key', $line->item_variant_id.':'.$normalized)->exists()) {
                    throw new BusinessRuleException('A counted serial is blank or already active.', 'serialized_count_duplicate');
                }
            }

            return;
        }
        $ids = array_map('intval', $resolution);
        $holdings = DB::table('stock_serial_holdings')->whereIn('id', $ids)->where('active', true)
            ->where('location_id', $count->location_id)->where('item_variant_id', $line->item_variant_id)
            ->where('condition', $line->condition)->get();
        if ($holdings->count() !== $units) {
            throw new BusinessRuleException('Choose the active serials that are missing from this count.', 'serialized_count_invalid_holdings');
        }
    }

    private function postSerialResolution(User $actor, object $count, object $line, int $difference, int $adjustmentId): void
    {
        $variant = DB::table('item_variants')->where('id', $line->item_variant_id)->first();
        if ($difference === 0 || $variant?->tracking_mode !== 'serialized') {
            return;
        }
        $resolution = json_decode($line->serial_resolution ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        if ($difference > 0) {
            foreach ($resolution as $serial) {
                $serial = trim((string) $serial);
                $normalized = mb_strtolower($serial);
                $holdingId = DB::table('stock_serial_holdings')->insertGetId([
                    'item_variant_id' => $line->item_variant_id, 'location_id' => $count->location_id,
                    'receipt_serial_id' => null, 'serial' => $serial, 'normalized_serial' => $normalized,
                    'condition' => $line->condition, 'active_lookup_key' => $line->item_variant_id.':'.$normalized,
                    'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('stock_serial_events')->insert([
                    'stock_serial_holding_id' => $holdingId, 'event' => 'count_added', 'source_type' => 'stock_adjustment',
                    'source_id' => $adjustmentId, 'actor_id' => $actor->id, 'from_condition' => null,
                    'to_condition' => $line->condition, 'created_at' => now(),
                ]);
            }

            return;
        }
        foreach (array_map('intval', $resolution) as $holdingId) {
            $holding = DB::table('stock_serial_holdings')->where('id', $holdingId)->lockForUpdate()->first();
            DB::table('stock_serial_holdings')->where('id', $holdingId)->update([
                'active' => false, 'active_lookup_key' => null, 'released_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('stock_serial_events')->insert([
                'stock_serial_holding_id' => $holdingId, 'event' => 'count_removed', 'source_type' => 'stock_adjustment',
                'source_id' => $adjustmentId, 'actor_id' => $actor->id, 'from_condition' => $holding->condition,
                'to_condition' => null, 'created_at' => now(),
            ]);
        }
    }

    private function signedQuantity(int $quantity): string
    {
        return ($quantity < 0 ? '-' : '').ExactMath::formatQuantity(abs($quantity));
    }
}
