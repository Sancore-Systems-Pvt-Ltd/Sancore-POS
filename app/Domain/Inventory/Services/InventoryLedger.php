<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Pricing\Services\ExactMath;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class InventoryLedger
{
    public function __construct(private readonly OperationsAudit $audit) {}

    public function balance(int $locationId, int $variantId, string $condition = 'sellable'): int
    {
        $opening = $condition === 'sellable'
            ? (int) round(((float) DB::table('opening_stock')->where('location_id', $locationId)
                ->where('item_variant_id', $variantId)->sum('available_quantity')) * ExactMath::QUANTITY_SCALE)
            : 0;
        $movements = (int) round(((float) DB::table('stock_movements')->where('location_id', $locationId)
            ->where('item_variant_id', $variantId)->where('condition', $condition)->sum('quantity')) * ExactMath::QUANTITY_SCALE);

        return $opening + $movements;
    }

    public function reserved(int $locationId, int $variantId): int
    {
        $rows = DB::table('stock_reservations')->where('location_id', $locationId)
            ->where('item_variant_id', $variantId)->where('status', 'active')->get();

        return $rows->sum(fn ($row): int => max(0,
            ExactMath::parseQuantity((string) $row->quantity)
            - ExactMath::parseQuantity((string) $row->consumed_quantity)
            - ExactMath::parseQuantity((string) $row->released_quantity)
        ));
    }

    /**
     * Scaled sellable, quarantined, damaged and reserved quantities for many items at once, with the same rules as
     * balance() and reserved(), in three grouped queries (NFR-03). Keys are "location:variant"; items with no opening
     * stock, movement or active reservation at a location are absent (all zero).
     *
     * @param  list<int>  $locationIds
     * @param  list<int>|null  $variantIds  null for every item
     * @return array<string, array{sellable: int, quarantined: int, damaged: int, reserved: int}>
     */
    public function balances(array $locationIds, ?array $variantIds = null): array
    {
        $balances = [];
        if ($locationIds === []) {
            return $balances;
        }
        $add = function (object $row, string $field, int $scaled) use (&$balances): void {
            $key = $row->location_id.':'.$row->item_variant_id;
            $balances[$key] ??= ['sellable' => 0, 'quarantined' => 0, 'damaged' => 0, 'reserved' => 0];
            $balances[$key][$field] += $scaled;
        };
        $scope = fn ($query) => $query->whereIn('location_id', $locationIds)
            ->when($variantIds !== null, fn ($inner) => $inner->whereIn('item_variant_id', $variantIds));

        $scope(DB::table('opening_stock'))->whereNotNull('item_variant_id')->groupBy('location_id', 'item_variant_id')
            ->selectRaw('location_id, item_variant_id, SUM(available_quantity) as total')->get()
            ->each(fn ($row) => $add($row, 'sellable', $this->scaled($row->total)));
        $scope(DB::table('stock_movements'))->whereIn('condition', ['sellable', 'quarantined', 'damaged'])
            ->groupBy('location_id', 'item_variant_id', 'condition')
            ->selectRaw('location_id, item_variant_id, `condition`, SUM(quantity) as total')->get()
            ->each(fn ($row) => $add($row, $row->condition, $this->scaled($row->total)));
        $scope(DB::table('stock_reservations'))->where('status', 'active')->groupBy('location_id', 'item_variant_id')
            ->selectRaw('location_id, item_variant_id, SUM(GREATEST(quantity - consumed_quantity - released_quantity, 0)) as total')->get()
            ->each(fn ($row) => $add($row, 'reserved', $this->scaled($row->total)));

        return $balances;
    }

    /** A signed SQL decimal sum as an exact scaled integer. */
    private function scaled(string|int|float|null $total): int
    {
        if (! preg_match('/\A(-?)(\d+)(?:\.(\d+))?\z/', trim((string) ($total ?? '0')), $match)) {
            return (int) round(((float) $total) * ExactMath::QUANTITY_SCALE);
        }
        $value = ((int) $match[2]) * ExactMath::QUANTITY_SCALE + (int) str_pad(substr($match[3] ?? '', 0, 6), 6, '0');

        return $match[1] === '-' ? -$value : $value;
    }

    public function available(int $locationId, int $variantId): int
    {
        return max(0, $this->balance($locationId, $variantId) - $this->reserved($locationId, $variantId));
    }

    public function reserve(User $actor, int $locationId, int $variantId, int $orderLineId, int $requested): int
    {
        $this->lockVariant($locationId, $variantId);
        $existing = DB::table('stock_reservations')->where('sales_order_line_id', $orderLineId)->lockForUpdate()->first();
        if ($existing !== null) {
            return ExactMath::parseQuantity((string) $existing->quantity);
        }
        $quantity = min($requested, $this->available($locationId, $variantId));
        DB::table('stock_reservations')->insert([
            'location_id' => $locationId, 'item_variant_id' => $variantId, 'sales_order_line_id' => $orderLineId,
            'quantity' => ExactMath::formatQuantity($quantity), 'consumed_quantity' => '0.000000',
            'released_quantity' => '0.000000', 'status' => $quantity > 0 ? 'active' : 'released',
            'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $quantity;
    }

    public function releaseReservation(int $orderLineId, int $quantity): void
    {
        $reservation = DB::table('stock_reservations')->where('sales_order_line_id', $orderLineId)->lockForUpdate()->first();
        if ($reservation === null || $quantity < 1) {
            return;
        }
        $total = ExactMath::parseQuantity((string) $reservation->quantity);
        $consumed = ExactMath::parseQuantity((string) $reservation->consumed_quantity);
        $released = ExactMath::parseQuantity((string) $reservation->released_quantity);
        $next = min($total - $consumed, $released + $quantity);
        DB::table('stock_reservations')->where('id', $reservation->id)->update([
            'released_quantity' => ExactMath::formatQuantity($next),
            'status' => $consumed + $next >= $total ? 'released' : 'active', 'updated_at' => now(),
        ]);
    }

    public function dispatch(User $actor, int $fulfillmentLineId, int $locationId, int $variantId, int $quantity, array $serialHoldingIds = [], ?int $orderLineId = null): int
    {
        $this->lockVariant($locationId, $variantId);
        // Stock reserved for other orders is not free (BR-03): only unreserved stock plus this
        // order line's own remaining reservation may be dispatched.
        $ownReservation = $orderLineId === null ? 0 : $this->remainingReservation($orderLineId);
        if ($quantity < 1 || $this->balance($locationId, $variantId) < $quantity
            || $this->available($locationId, $variantId) + $ownReservation < $quantity) {
            throw new BusinessRuleException('There is not enough available stock to dispatch this quantity. Reserved stock belongs to customer orders.', 'insufficient_stock');
        }
        $variant = DB::table('item_variants')->where('id', $variantId)->first();
        if ($variant === null || ! $variant->active) {
            throw new BusinessRuleException('The item is inactive or unavailable.', 'inactive_sale_item');
        }
        if ($variant->tracking_mode === 'serialized') {
            if ($quantity % ExactMath::QUANTITY_SCALE !== 0 || count(array_unique($serialHoldingIds)) !== intdiv($quantity, ExactMath::QUANTITY_SCALE)) {
                throw new BusinessRuleException('Select exactly one available serial for each dispatched unit.', 'serial_quantity_mismatch');
            }
            $holdings = DB::table('stock_serial_holdings')->whereIn('id', $serialHoldingIds)->lockForUpdate()->get();
            if ($holdings->count() !== count($serialHoldingIds) || $holdings->contains(fn ($row): bool => (int) $row->location_id !== $locationId || (int) $row->item_variant_id !== $variantId
                || ! $row->active || $row->condition !== 'sellable')) {
                throw new BusinessRuleException('One or more selected serials are no longer available.', 'serial_unavailable');
            }
        } elseif ($serialHoldingIds !== []) {
            throw new BusinessRuleException('Serials are only accepted for serialized items.', 'unexpected_serials');
        }

        $movementId = DB::table('stock_movements')->insertGetId([
            'location_id' => $locationId, 'item_variant_id' => $variantId,
            'quantity' => '-'.ExactMath::formatQuantity($quantity), 'condition' => 'sellable',
            'movement_kind' => 'dispatch', 'source_type' => 'sales_fulfillment_line',
            'source_id' => $fulfillmentLineId, 'source_line_id' => $fulfillmentLineId,
            'operator_id' => $actor->id, 'effective_date' => now()->toDateString(), 'created_at' => now(),
        ]);

        if ($orderLineId !== null) {
            $reservation = DB::table('stock_reservations')->where('sales_order_line_id', $orderLineId)->lockForUpdate()->first();
            if ($reservation !== null) {
                $total = ExactMath::parseQuantity((string) $reservation->quantity);
                $consumed = ExactMath::parseQuantity((string) $reservation->consumed_quantity);
                $released = ExactMath::parseQuantity((string) $reservation->released_quantity);
                $fromReservation = min($quantity, max(0, $total - $consumed - $released));
                $next = $consumed + $fromReservation;
                DB::table('stock_reservations')->where('id', $reservation->id)->update([
                    'consumed_quantity' => ExactMath::formatQuantity($next),
                    'status' => $next + $released >= $total ? 'consumed' : 'active', 'updated_at' => now(),
                ]);
            }
        }

        foreach ($serialHoldingIds as $holdingId) {
            $holding = DB::table('stock_serial_holdings')->where('id', $holdingId)->first();
            DB::table('stock_serial_holdings')->where('id', $holdingId)->update([
                'active' => false, 'active_lookup_key' => null, 'released_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('stock_serial_events')->insert([
                'stock_serial_holding_id' => $holdingId, 'event' => 'dispatched',
                'source_type' => 'sales_fulfillment_line', 'source_id' => $fulfillmentLineId,
                'actor_id' => $actor->id, 'from_condition' => $holding->condition, 'to_condition' => null, 'created_at' => now(),
            ]);
        }

        return $movementId;
    }

    public function receiveReturn(User $actor, int $returnLineId, int $locationId, int $variantId, int $quantity, string $condition, array $serialHoldingIds = []): void
    {
        if ($quantity < 1 || ! in_array($condition, ['sellable', 'quarantined', 'damaged'], true)) {
            return;
        }
        $this->lockVariant($locationId, $variantId);
        DB::table('stock_movements')->insert([
            'location_id' => $locationId, 'item_variant_id' => $variantId,
            'quantity' => ExactMath::formatQuantity($quantity), 'condition' => $condition,
            'movement_kind' => 'sale_return', 'source_type' => 'customer_return_line',
            'source_id' => $returnLineId, 'source_line_id' => $returnLineId,
            'operator_id' => $actor->id, 'effective_date' => now()->toDateString(), 'created_at' => now(),
        ]);
        foreach ($serialHoldingIds as $holdingId) {
            $holding = DB::table('stock_serial_holdings')->where('id', $holdingId)->lockForUpdate()->first();
            if ($holding === null || $holding->active || (int) $holding->item_variant_id !== $variantId) {
                throw new BusinessRuleException('A returned serial must belong to the original dispatched item.', 'invalid_return_serial');
            }
            $activeKey = $variantId.':'.$holding->normalized_serial;
            if (DB::table('stock_serial_holdings')->where('active_lookup_key', $activeKey)->exists()) {
                throw new BusinessRuleException('The returned serial is already active in inventory.', 'duplicate_return_serial');
            }
            DB::table('stock_serial_holdings')->where('id', $holdingId)->update([
                'location_id' => $locationId, 'condition' => $condition, 'active' => true,
                'active_lookup_key' => $activeKey, 'released_at' => null, 'updated_at' => now(),
            ]);
            DB::table('stock_serial_events')->insert([
                'stock_serial_holding_id' => $holdingId, 'event' => 'returned',
                'source_type' => 'customer_return_line', 'source_id' => $returnLineId,
                'actor_id' => $actor->id, 'from_condition' => null, 'to_condition' => $condition, 'created_at' => now(),
            ]);
        }
    }

    public function moveCondition(User $actor, int $locationId, int $variantId, int $quantity, string $from, string $to, string $reason, int $sourceId): void
    {
        $this->lockVariant($locationId, $variantId);
        if ($quantity < 1 || $from === $to || $this->balance($locationId, $variantId, $from) < $quantity) {
            throw new BusinessRuleException('The requested stock condition move is invalid.', 'invalid_condition_move');
        }
        foreach ([[$from, -$quantity, 'condition_out'], [$to, $quantity, 'condition_in']] as [$condition, $delta, $kind]) {
            DB::table('stock_movements')->insert([
                'location_id' => $locationId, 'item_variant_id' => $variantId,
                'quantity' => ($delta < 0 ? '-' : '').ExactMath::formatQuantity(abs($delta)), 'condition' => $condition,
                'movement_kind' => $kind, 'source_type' => 'condition_change', 'source_id' => $sourceId,
                'source_line_id' => $sourceId, 'operator_id' => $actor->id,
                'effective_date' => now()->toDateString(), 'created_at' => now(),
            ]);
        }
        $this->audit->record($actor->id, 'INV', 'stock_condition_moved', 'item_variant', $variantId, [
            'from' => $from, 'to' => $to, 'quantity' => ExactMath::formatQuantity($quantity), 'reason' => $reason,
        ]);
    }

    /** Adds up to $additional reserved quantity from what is available now; returns the amount added. */
    public function increaseReservation(User $actor, int $locationId, int $variantId, int $orderLineId, int $additional): int
    {
        $this->lockVariant($locationId, $variantId);
        $reservation = DB::table('stock_reservations')->where('sales_order_line_id', $orderLineId)->lockForUpdate()->first();
        if ($reservation === null) {
            return $this->reserve($actor, $locationId, $variantId, $orderLineId, $additional);
        }
        $extra = min($additional, $this->available($locationId, $variantId));
        if ($extra > 0) {
            DB::table('stock_reservations')->where('id', $reservation->id)->update([
                'quantity' => ExactMath::formatQuantity(ExactMath::parseQuantity((string) $reservation->quantity) + $extra),
                'status' => 'active', 'updated_at' => now(),
            ]);
        }

        return max(0, $extra);
    }

    public function remainingReservation(int $orderLineId): int
    {
        $reservation = DB::table('stock_reservations')->where('sales_order_line_id', $orderLineId)->where('status', 'active')->first();

        return $reservation === null ? 0 : max(0,
            ExactMath::parseQuantity((string) $reservation->quantity)
            - ExactMath::parseQuantity((string) $reservation->consumed_quantity)
            - ExactMath::parseQuantity((string) $reservation->released_quantity));
    }

    private function lockVariant(int $locationId, int $variantId): void
    {
        $location = DB::table('locations')->where('id', $locationId)->lockForUpdate()->first();
        $variant = DB::table('item_variants')->where('id', $variantId)->lockForUpdate()->first();
        if ($location === null || ! $location->active || $variant === null) {
            throw new BusinessRuleException('The stock scope is invalid.', 'invalid_stock_scope');
        }
    }
}
