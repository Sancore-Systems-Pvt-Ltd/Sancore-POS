@extends('layouts.app')

@section('title', 'Opening stock and sample sales')

@section('content')
    @php
        $fieldClass = 'mt-1 block w-full rounded border border-gray-400 bg-white p-2';
        $buttonClass = 'rounded bg-gray-900 px-4 py-2 text-white';
        $openingFields = [
            'quantity' => ['Opening quantity', 'number', 'Enter the number of whole units at the location.'],
            'unit_cost_minor' => ['Unit cost in minor currency units', 'number', 'Enter the acquisition cost per unit. For LKR, 100 minor units equal Rs. 1.'],
            'selling_price_minor' => ['Selling price in minor currency units', 'number', 'This price fills in automatically when the item is selected for a sale.'],
        ];
        $saleFields = [
            'quantity' => ['Quantity sold', 'Enter the number of whole units to deduct from stock.'],
        ];
    @endphp

    <div class="mx-auto max-w-4xl space-y-6 px-6 py-8">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-2xl font-bold">Opening stock and sample sales</h1>
            <div class="flex items-center gap-4">
                @if ($admin)
                    <a href="{{ route('organization.show') }}#setup-readiness" class="underline">Back to setup</a>
                @endif
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="rounded border border-gray-400 bg-white px-3 py-2">Sign out</button>
                </form>
            </div>
        </header>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        <p>Use this setup flow for whole-unit stock and a single-item sample sale. Posting changes the stock balance in this workspace.</p>

        @if ($admin)
            <section class="rounded-lg border bg-white p-5">
                <h2 class="text-xl font-semibold">Post opening stock</h2>
                @if ($locations->isEmpty())
                    <p class="mt-3">Add an active location in business setup first.</p>
                @else
                    <form method="POST" action="{{ route('organization.opening-stock') }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                        @csrf
                        <input type="hidden" name="form" value="opening">
                        <x-setup-field label="Location" description="Choose where this stock is held." help-id="opening-location-help">
                            <select name="location_id" required aria-describedby="opening-location-help" class="{{ $fieldClass }}">
                                <option value="">Choose a location</option>
                                @foreach ($locations as $location)
                                    <option value="{{ $location->id }}" @selected(old('location_id') == $location->id)>{{ $location->name }}</option>
                                @endforeach
                            </select>
                        </x-setup-field>
                        <x-setup-field label="Catalogue item" description="Choose an active physical sellable identity." help-id="opening-item-help">
                            <select name="item_variant_id" required aria-describedby="opening-item-help" class="{{ $fieldClass }}">
                                <option value="">Choose an item</option>
                                @foreach ($catalogueVariants as $variant)
                                    <option value="{{ $variant->id }}" @selected(old('item_variant_id') == $variant->id)>{{ $variant->name }} ({{ $variant->sku }})</option>
                                @endforeach
                            </select>
                        </x-setup-field>
                        @foreach ($openingFields as $name => [$label, $type, $description])
                            <x-setup-field :label="$label" :description="$description" :help-id="'opening-' . $name . '-help'">
                                <input type="{{ $type }}" name="{{ $name }}" required aria-describedby="opening-{{ $name }}-help"
                                       class="{{ $fieldClass }}" value="{{ old('form') === 'opening' ? old($name) : '' }}"
                                       @if ($type === 'number') min="{{ $name === 'unit_cost_minor' ? 0 : 1 }}" step="1" @endif>
                            </x-setup-field>
                        @endforeach
                        <div class="sm:col-span-2"><button class="{{ $buttonClass }}">Post opening stock</button></div>
                    </form>
                @endif
            </section>
            @if ($stock->isNotEmpty())
                <section class="rounded-lg border bg-white p-5">
                    <h2 class="text-xl font-semibold">Item selling prices</h2>
                    <p class="mt-2">Set or update the price each item uses on sample sales.</p>
                    @foreach ($stock as $item)
                        <form method="POST" action="{{ route('organization.opening-stock.price', $item->id) }}" class="mt-4 flex flex-wrap items-end gap-3">
                            @csrf
                            @method('PATCH')
                            <label class="grow">
                                {{ $item->name }} ({{ $item->sku }}) at {{ $locations->firstWhere('id', $item->location_id)?->name }}
                                <input type="number" name="selling_price_minor" min="1" max="1000000000" step="1" required
                                       aria-label="Selling price in minor currency units for {{ $item->name }}"
                                       value="{{ $item->selling_price_minor }}" class="{{ $fieldClass }}">
                            </label>
                            <button class="{{ $buttonClass }}">Save price</button>
                        </form>
                    @endforeach
                </section>
            @endif
        @endif

        <section id="sample-sale" class="rounded-lg border bg-white p-5">
            <h2 class="text-xl font-semibold">Post a sample sale</h2>
            @if ($registers->isEmpty() || $stock->isEmpty() || $tenders->isEmpty())
                <p class="mt-3">To post a sample sale, you need access to an active register, available opening stock at its location, and an active payment method.</p>
            @else
                <form method="POST" action="{{ route('setup-sales.store') }}" data-sample-sale class="mt-4 grid gap-4 sm:grid-cols-2">
                    @csrf
                    <input type="hidden" name="form" value="sale">
                    <input type="hidden" name="request_id" value="{{ old('request_id', $requestId) }}">
                    @foreach ([
                        'register_id' => ['Register', 'Choose the register for this sale.', $registers],
                        'opening_stock_id' => ['Item', 'Choose a posted opening stock item from the same location as the register.', $stock],
                        'tender_id' => ['Payment method', 'Choose how the sample payment was received.', $tenders],
                    ] as $name => [$label, $description, $options])
                        <x-setup-field :label="$label" :description="$description" :help-id="'sale-' . $name . '-help'">
                            <select id="sale-{{ $name }}" name="{{ $name }}" required aria-describedby="sale-{{ $name }}-help" class="{{ $fieldClass }}">
                                <option value="">Choose {{ strtolower($label) }}</option>
                                @foreach ($options as $option)
                                    <option value="{{ $option->id }}" @selected(old($name) == $option->id)
                                        @if ($name === 'opening_stock_id') data-unit-price="{{ $option->selling_price_minor }}" @endif
                                        @if ($name === 'tender_id') data-tender-type="{{ $option->type }}" @endif>
                                        {{ $option->name }}
                                        @if ($name === 'register_id') ({{ $option->location_name }} / {{ $option->code }}) @endif
                                        @if ($name === 'opening_stock_id') ({{ $option->sku }}, {{ $option->available_quantity }} available) @endif
                                    </option>
                                @endforeach
                            </select>
                        </x-setup-field>
                    @endforeach
                    @foreach ($saleFields as $name => [$label, $description])
                        <x-setup-field :label="$label" :description="$description" :help-id="'sale-' . $name . '-help'">
                            <input id="sale-{{ $name }}" type="number" name="{{ $name }}" required min="1" step="1"
                                   max="1000000"
                                   aria-describedby="sale-{{ $name }}-help" class="{{ $fieldClass }}"
                                   value="{{ old('form') === 'sale' ? old($name) : '' }}">
                        </x-setup-field>
                    @endforeach
                    <div>
                        <label for="sale-unit-price">Unit price in minor currency units</label>
                        <input id="sale-unit-price" type="number" name="unit_price_minor" min="1"
                               max="1000000000" step="1" readonly disabled placeholder="Select an item"
                               aria-describedby="sale-unit-price-help" class="{{ $fieldClass }} read-only:bg-gray-100">
                        @if ($canOverridePrice || $canRequestApproval)
                            <label class="mt-2 flex items-center gap-2 text-sm">
                                <input type="checkbox" name="override_price" value="1" disabled>
                                Edit price for this sale
                            </label>
                            @if (! $canOverridePrice)
                                <label class="mt-2 block text-sm">Approved exception
                                    <select name="approval_id" class="{{ $fieldClass }}">
                                        <option value="">Choose an approval</option>
                                        @foreach ($approvedPriceOverrides as $approval)
                                            <option value="{{ $approval->id }}">Approval #{{ $approval->id }} — register {{ $approval->register_id }} — amount {{ $approval->amount_minor }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <a href="{{ route('approvals.index') }}" class="mt-2 inline-block text-sm underline">Request price override approval</a>
                            @endif
                        @endif
                        <p id="sale-unit-price-help" class="mt-1 text-sm text-gray-700">Uses the item’s saved selling price.</p>
                    </div>
                    <div>
                        <label for="sale-payment-amount">Payment amount in minor currency units</label>
                        <input id="sale-payment-amount" name="amount_minor" type="number" min="1" max="1000000000000000"
                               step="1" placeholder="Calculated total" readonly disabled
                               class="{{ $fieldClass }} read-only:bg-gray-100" aria-describedby="sale-payment-help">
                        <label class="mt-2 flex items-center gap-2 text-sm">
                            <input type="checkbox" data-edit-payment disabled>
                            Edit cash received
                        </label>
                        <p id="sale-payment-help" class="mt-1 text-sm text-gray-700">
                            Sale total <output data-sale-total>—</output>
                            <span class="mx-1" aria-hidden="true">·</span>
                            Change due <output data-sale-change>—</output>
                        </p>
                    </div>
                    <div class="sm:col-span-2"><button class="{{ $buttonClass }}">Post sample sale</button></div>
                </form>
            @endif
        </section>
        @if ($sales->isNotEmpty())
            <section class="rounded-lg border bg-white p-5">
                <h2 class="text-xl font-semibold">Recent sample receipts</h2>
                <ul class="mt-3 space-y-2">
                    @foreach ($sales as $sale)
                        <li><a href="{{ route('setup-sales.receipt', $sale->id) }}" class="underline">{{ $sale->document_number }}</a></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
@endsection
