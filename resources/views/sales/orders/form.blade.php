@extends('layouts.app')
@use('App\Shared\Support\Money')
@section('title', ($order ? 'Edit '.('draft #'.$order->id) : 'New sales order').' | SanCore POS')
@section('content')
@php
    $oldLines = old('lines');
    $rows = $oldLines !== null ? collect($oldLines) : $lines->map(fn ($line) => ['item_variant_id' => $line->item_variant_id, 'quantity' => Money::quantity($line->ordered_quantity)]);
    $rows = $rows->values()->pad(max(6, $rows->count() + 2), ['item_variant_id' => '', 'quantity' => '']);
@endphp
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales orders</p><h1 class="app-page-title">{{ $order ? 'Edit draft order #'.$order->id : 'New sales order' }}</h1>
            <p class="app-page-description">Drafts can be edited freely. Confirming the order reserves available stock and fixes the prices.</p></div>
        <a href="{{ $order ? route('sales.orders.show', $order->id) : route('sales.index') }}" class="app-button-secondary">Cancel</a>
    </header>

    <form method="GET" action="{{ $order ? route('sales.orders.edit', $order->id) : route('sales.orders.create') }}" class="app-panel flex flex-wrap items-end gap-3 p-4">
        <label class="app-label min-w-64 flex-1">Customer
            <select name="customer_id" class="app-input" required>
                <option value="">Choose a customer</option>
                @foreach($customers as $customer)<option value="{{ $customer->id }}" @selected($customerId === (int) $customer->id)>{{ $customer->display_name }} · {{ $customer->account_number }}</option>@endforeach
            </select>
            <span class="app-help">Choosing the customer loads their delivery addresses.</span>
        </label>
        <button class="app-button-secondary">Load customer</button>
    </form>

    @if($customerId)
    <form method="POST" action="{{ $order ? route('sales.orders.update', $order->id) : route('sales.orders.store') }}" class="space-y-6">
        @csrf
        @if($order) @method('PUT') @endif
        <input type="hidden" name="customer_id" value="{{ $customerId }}">
        <x-form-errors />
        <section class="app-panel">
            <div class="app-panel-header"><h2 class="app-section-title">Order details</h2></div>
            <div class="app-form-grid p-4">
                <label class="app-label">Fulfilling location
                    <select name="location_id" class="app-input" required>
                        @foreach($locations as $location)<option value="{{ $location->id }}" @selected((int) old('location_id', $order?->location_id) === (int) $location->id)>{{ $location->name }}</option>@endforeach
                    </select>
                    <x-form-errors field="location_id" />
                </label>
                <label class="app-label">Order date<input type="date" name="order_date" class="app-input" required value="{{ old('order_date', $order?->order_date ?? now()->toDateString()) }}"><x-form-errors field="order_date" /></label>
                <label class="app-label">Expected delivery<input type="date" name="expected_date" class="app-input" value="{{ old('expected_date', $order?->expected_date) }}"><x-form-errors field="expected_date" /></label>
                <label class="app-label">Customer reference<input name="customer_reference" maxlength="120" class="app-input" value="{{ old('customer_reference', $order?->customer_reference) }}" placeholder="Customer PO number"><x-form-errors field="customer_reference" /></label>
                <label class="app-label">Shipping address
                    <select name="shipping_address_id" class="app-input">
                        <option value="">Customer collects</option>
                        @foreach($addresses as $address)<option value="{{ $address->id }}" @selected((int) old('shipping_address_id', $order?->shipping_address_id) === (int) $address->id)>{{ $address->label ?? ucfirst($address->type) }}: {{ $address->line_1 }}, {{ $address->city }}</option>@endforeach
                    </select>
                    <span class="app-help">Addresses are managed on the customer record. The chosen address is copied onto the order.</span>
                    <x-form-errors field="shipping_address_id" />
                </label>
                <label class="app-label flex items-center gap-2"><input type="hidden" name="collect_on_delivery" value="0"><input type="checkbox" name="collect_on_delivery" value="1" @checked(old('collect_on_delivery', $order?->collect_on_delivery))> Collect payment on delivery</label>
                <label class="app-label sm:col-span-2">Delivery instructions<textarea name="delivery_details" rows="2" maxlength="2000" class="app-input">{{ old('delivery_details', $order?->delivery_details) }}</textarea></label>
            </div>
        </section>
        <section class="app-panel">
            <div class="app-panel-header"><div><h2 class="app-section-title">Items</h2><p class="app-help">Leave unused rows empty. Prices come from the customer's price list on the order date.</p></div></div>
            <x-form-errors field="lines" />
            <div class="app-table-wrap"><table class="app-table">
                <thead><tr><th scope="col">#</th><th scope="col">Item</th><th scope="col" class="w-40">Quantity</th></tr></thead>
                <tbody>
                @foreach($rows as $index => $row)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td><label class="sr-only" for="line-{{ $index }}-item">Item for line {{ $index + 1 }}</label>
                            <select id="line-{{ $index }}-item" name="lines[{{ $index }}][item_variant_id]" class="app-input-sm w-full">
                                <option value="">—</option>
                                @foreach($items as $item)<option value="{{ $item->id }}" @selected((int) ($row['item_variant_id'] ?? 0) === (int) $item->id)>{{ $item->sku }} · {{ $item->name }}</option>@endforeach
                            </select>
                            <x-form-errors field="lines.{{ $index }}.item_variant_id" />
                        </td>
                        <td><label class="sr-only" for="line-{{ $index }}-qty">Quantity for line {{ $index + 1 }}</label>
                            <input id="line-{{ $index }}-qty" name="lines[{{ $index }}][quantity]" inputmode="decimal" class="app-input-sm w-full" value="{{ $row['quantity'] ?? '' }}">
                            <x-form-errors field="lines.{{ $index }}.quantity" />
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        <div class="flex justify-end gap-2"><button class="app-button-primary">{{ $order ? 'Save changes' : 'Save draft order' }}</button></div>
    </form>
    @endif
</div>
@endsection
