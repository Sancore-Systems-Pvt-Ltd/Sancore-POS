<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\ApprovalService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class StockConditionService
{
    public function __construct(
        private readonly InventoryLedger $inventory,
        private readonly FifoCosting $costing,
        private readonly AllocateSalesNumber $numbers,
        private readonly ApprovalService $approvals,
        private readonly OperationsAudit $audit,
        private readonly PeriodGuard $periods,
    ) {}

    public function post(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $existing = DB::table('stock_condition_changes')->where('posting_key', $data['posting_key'])->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $locationId = (int) $data['location_id'];
            $this->periods->assertOpen(now()->toDateString());
            $variantId = (int) $data['item_variant_id'];
            $quantity = ExactMath::parseQuantity((string) $data['quantity']);
            $action = (string) $data['action'];
            $from = (string) $data['from_condition'];
            $to = match ($action) {
                'quarantine' => 'quarantined',
                'release' => 'sellable',
                'damage' => 'damaged',
                'write_off' => null,
                default => throw new BusinessRuleException('Choose quarantine, release, damage or write-off.', 'invalid_condition_action'),
            };
            if (($action === 'quarantine' && $from !== 'sellable')
                || ($action === 'release' && $from !== 'quarantined')
                || ($action === 'damage' && ! in_array($from, ['sellable', 'quarantined'], true))
                || $quantity < 1 || trim((string) $data['reason']) === ''
                || $this->inventory->balance($locationId, $variantId, $from) < $quantity) {
                throw new BusinessRuleException('The stock condition change is invalid or would make stock negative.', 'invalid_condition_move');
            }
            $variant = DB::table('item_variants')->where('id', $variantId)->where('active', true)->lockForUpdate()->first();
            if ($variant === null) {
                throw new BusinessRuleException('Choose an active item variant.', 'invalid_stock_scope');
            }
            $serialIds = array_values(array_unique(array_map('intval', $data['serial_holding_ids'] ?? [])));
            if ($variant->tracking_mode === 'serialized') {
                if ($quantity % ExactMath::QUANTITY_SCALE !== 0 || count($serialIds) !== intdiv($quantity, ExactMath::QUANTITY_SCALE)) {
                    throw new BusinessRuleException('Select exactly one serial for each unit moved.', 'serial_quantity_mismatch');
                }
                $holdings = DB::table('stock_serial_holdings')->whereIn('id', $serialIds)->where('active', true)->lockForUpdate()->get();
                if ($holdings->count() !== count($serialIds) || $holdings->contains(fn ($holding): bool => (int) $holding->location_id !== $locationId
                    || (int) $holding->item_variant_id !== $variantId || $holding->condition !== $from)) {
                    throw new BusinessRuleException('Every selected serial must be active in the source condition.', 'invalid_condition_serial');
                }
            } elseif ($serialIds !== []) {
                throw new BusinessRuleException('Serials are only valid for serialized items.', 'unexpected_serials');
            }
            $unitCost = (int) $variant->purchase_price_minor;
            $value = ExactMath::multiplyDivideHalfUp($quantity, $unitCost, ExactMath::QUANTITY_SCALE);
            $approvalId = empty($data['approval_id']) ? null : (int) $data['approval_id'];
            $threshold = (int) (DB::table('business_settings')->where('id', 1)->value('approval_threshold_minor') ?? PHP_INT_MAX);
            if ($action === 'write_off' && $value > $threshold) {
                if ($approvalId === null || ! $this->approvals->check($actor, $approvalId, PermissionCode::InventoryAdjustmentsPost, $locationId, null, $value)) {
                    throw new BusinessRuleException('This write-off needs an exact approved inventory adjustment exception.', 'write_off_approval_required');
                }
                $this->approvals->consume($actor, $approvalId, PermissionCode::InventoryAdjustmentsPost, $locationId, null, $value);
            }
            $changeId = DB::table('stock_condition_changes')->insertGetId([
                'posting_key' => $data['posting_key'], 'number' => ($this->numbers)($locationId, 'COND'),
                'location_id' => $locationId, 'item_variant_id' => $variantId, 'action' => $action,
                'from_condition' => $from, 'to_condition' => $to, 'quantity' => ExactMath::formatQuantity($quantity),
                'value_minor' => $action === 'write_off' ? -$value : null,
                'serial_holding_ids' => $serialIds === [] ? null : json_encode($serialIds, JSON_THROW_ON_ERROR),
                'reason' => trim((string) $data['reason']), 'approval_id' => $approvalId,
                'posted_by' => $actor->id, 'posted_at' => now(), 'created_at' => now(),
            ]);
            DB::table('stock_movements')->insert([
                'location_id' => $locationId, 'item_variant_id' => $variantId,
                'quantity' => '-'.ExactMath::formatQuantity($quantity), 'condition' => $from,
                'movement_kind' => $action === 'write_off' ? 'write_off' : 'condition_out',
                'source_type' => 'stock_condition_change', 'source_id' => $changeId, 'source_line_id' => $changeId,
                'operator_id' => $actor->id, 'effective_date' => now()->toDateString(), 'created_at' => now(),
            ]);
            if ($to !== null) {
                DB::table('stock_movements')->insert([
                    'location_id' => $locationId, 'item_variant_id' => $variantId,
                    'quantity' => ExactMath::formatQuantity($quantity), 'condition' => $to,
                    'movement_kind' => 'condition_in', 'source_type' => 'stock_condition_change',
                    'source_id' => $changeId, 'source_line_id' => $changeId, 'operator_id' => $actor->id,
                    'effective_date' => now()->toDateString(), 'created_at' => now(),
                ]);
            }
            $adjustmentId = null;
            if ($action === 'write_off') {
                $before = $this->inventory->balance($locationId, $variantId, $from) + $quantity;
                $adjustmentId = DB::table('stock_adjustments')->insertGetId([
                    'posting_key' => $data['posting_key'], 'number' => ($this->numbers)($locationId, 'ADJ'),
                    'stock_count_line_id' => null, 'location_id' => $locationId, 'item_variant_id' => $variantId,
                    'condition' => $from, 'quantity' => '-'.ExactMath::formatQuantity($quantity),
                    'before_quantity' => ExactMath::formatQuantity($before), 'after_quantity' => ExactMath::formatQuantity($before - $quantity),
                    'value_minor' => -$value, 'reason' => trim((string) $data['reason']),
                    'approved_by' => $actor->id, 'posted_by' => $actor->id, 'posted_at' => now(),
                ]);
                // FIFO layers back stock in every condition, so a write-off releases cost whatever the source condition.
                $cost = $this->costing->postStockAdjustment($actor, $adjustmentId, $locationId, $variantId, -$quantity, $unitCost, now()->toDateString());
                DB::table('stock_adjustments')->where('id', $adjustmentId)->update(['value_minor' => $cost]);
                DB::table('stock_condition_changes')->where('id', $changeId)->update(['value_minor' => $cost]);
                DB::table('stock_condition_changes')->where('id', $changeId)->update(['stock_adjustment_id' => $adjustmentId]);
            }
            foreach ($serialIds as $holdingId) {
                $holding = DB::table('stock_serial_holdings')->where('id', $holdingId)->first();
                DB::table('stock_serial_holdings')->where('id', $holdingId)->update($to === null ? [
                    'active' => false, 'active_lookup_key' => null, 'released_at' => now(), 'updated_at' => now(),
                ] : ['condition' => $to, 'updated_at' => now()]);
                DB::table('stock_serial_events')->insert([
                    'stock_serial_holding_id' => $holdingId, 'event' => $action,
                    'source_type' => 'stock_condition_change', 'source_id' => $changeId,
                    'actor_id' => $actor->id, 'from_condition' => $holding->condition,
                    'to_condition' => $to, 'created_at' => now(),
                ]);
            }
            $this->audit->record($actor->id, 'INV', 'stock_condition_changed', 'stock_condition_change', $changeId, [
                'action' => $action, 'from' => $from, 'to' => $to, 'quantity' => ExactMath::formatQuantity($quantity),
                'approval_id' => $approvalId, 'stock_adjustment_id' => $adjustmentId,
            ]);

            return $changeId;
        }, 3);
    }
}
