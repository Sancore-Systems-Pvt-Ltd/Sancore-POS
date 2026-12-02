@extends('layouts.app')

@section('title', 'Pricing, taxes and calculations')

@section('content')
@php
    $panel = 'rounded-xl border border-stone-200 bg-white p-5';
    $input = 'mt-1 w-full rounded-md border border-stone-300 bg-white px-3 py-2';
    $button = 'rounded-md bg-orange-700 px-4 py-2 font-semibold text-white hover:bg-orange-800';
@endphp
<div class="min-h-screen bg-stone-100 text-stone-950">
    <header class="border-b border-stone-200 bg-white">
        <div class="mx-auto flex max-w-7xl items-center justify-between px-6 py-5">
            <div><p class="text-sm font-bold tracking-widest text-orange-800 uppercase">Administration</p><h1 class="text-3xl font-bold">Pricing, taxes and calculations</h1></div>
            <div class="flex gap-3"><a class="rounded-md border border-stone-300 px-4 py-2 font-semibold" href="{{ route('catalogue.index') }}">Catalogue</a><a class="rounded-md border border-stone-300 px-4 py-2 font-semibold" href="/">Home</a></div>
        </div>
    </header>
    <main class="mx-auto max-w-7xl space-y-6 px-6 py-8">
        <section class="{{ $panel }}">
            <h2 class="text-xl font-bold">Price lists</h2>
            <div class="mt-4 overflow-x-auto"><table class="w-full text-left"><thead><tr class="border-b"><th class="p-2">Code</th><th>Name</th><th>Type</th><th>Priority</th><th>Effective</th><th>Status</th></tr></thead><tbody>
            @foreach($priceLists as $list)<tr class="border-b"><td class="p-2 font-semibold">{{ $list->code }}</td><td>{{ $list->name }}</td><td>{{ $list->kind }}</td><td>{{ $list->priority }}</td><td>{{ $list->effective_from }} – {{ $list->effective_to ?? 'open' }}</td><td>{{ $list->active ? 'Active' : 'Inactive' }}</td></tr>@endforeach
            </tbody></table></div>
            @if($canManagePrices)
            <form method="POST" action="{{ route('pricing.price-lists.store') }}" class="mt-5 grid gap-3 md:grid-cols-4">@csrf
                <label>Code<input class="{{ $input }}" name="code" required maxlength="40"></label><label>Name<input class="{{ $input }}" name="name" required maxlength="120"></label>
                <label>Type<select class="{{ $input }}" name="kind"><option value="customer">Customer</option></select></label><label>Priority<input class="{{ $input }}" type="number" name="priority" value="100" required></label>
                <input type="hidden" name="currency" value="{{ $currency }}"><label>Effective from<input class="{{ $input }}" type="date" name="effective_from" value="{{ now()->toDateString() }}" required></label>
                <label>Effective to<input class="{{ $input }}" type="date" name="effective_to"></label><div class="self-end"><button class="{{ $button }}">Create price list</button></div>
            </form>@endif
        </section>

        <section class="{{ $panel }}">
            <h2 class="text-xl font-bold">Effective retail prices</h2>
            <div class="mt-4 overflow-x-auto"><table class="w-full text-left"><thead><tr class="border-b"><th class="p-2">Item</th><th>List</th><th>Price</th><th>Tax basis</th><th>Tax</th><th>Effective</th></tr></thead><tbody>
            @foreach($priceEntries as $entry)<tr class="border-b"><td class="p-2">{{ $entry->item_name }} <span class="text-stone-500">{{ $entry->sku }}</span></td><td>{{ $entry->list_name }}</td><td>{{ $entry->unit_price_minor }} {{ $currency }} minor</td><td>{{ $entry->tax_basis }}</td><td>{{ $entry->tax_code ?? 'None' }}</td><td>{{ $entry->effective_from }} – {{ $entry->effective_to ?? 'open' }}</td></tr>@endforeach
            </tbody></table></div>
            @if($canManagePrices)
            <form method="POST" action="{{ route('pricing.entries.store') }}" class="mt-5 grid gap-3 md:grid-cols-4">@csrf
                <label>Price list<select class="{{ $input }}" name="price_list_id" required>@foreach($priceLists->where('active', true) as $list)<option value="{{ $list->id }}">{{ $list->name }}</option>@endforeach</select></label>
                <label>Item / SKU<select class="{{ $input }}" name="item_variant_id" required>@foreach($variants as $variant)<option value="{{ $variant->id }}">{{ $variant->item_name }} — {{ $variant->sku }}</option>@endforeach</select></label>
                <label>Price (minor units)<input class="{{ $input }}" type="number" min="0" name="unit_price_minor" required></label><label>Tax basis<select class="{{ $input }}" name="tax_basis"><option value="exclusive">Exclusive</option><option value="inclusive">Inclusive</option></select></label>
                <label>Tax profile<select class="{{ $input }}" name="tax_profile_id"><option value="">None</option>@foreach($taxProfiles->where('active', true) as $profile)<option value="{{ $profile->id }}">{{ $profile->code }}</option>@endforeach</select></label>
                <label>Effective from<input class="{{ $input }}" type="date" name="effective_from" value="{{ now()->toDateString() }}" required></label><label>Effective to<input class="{{ $input }}" type="date" name="effective_to"></label><div class="self-end"><button class="{{ $button }}">Add effective price</button></div>
            </form>@endif
        </section>

        <div class="grid gap-6 lg:grid-cols-2">
            <section class="{{ $panel }}"><h2 class="text-xl font-bold">Tax rates and exemptions</h2>
                <ul class="mt-3 space-y-1">@foreach($taxRates as $rate)<li>{{ $rate->profile_code }} — {{ number_format($rate->rate_ppm / 10000, 4) }}% ({{ $rate->effective_from }} – {{ $rate->effective_to ?? 'open' }})</li>@endforeach</ul>
                @if($canManageTaxes)<form method="POST" action="{{ route('pricing.tax-profiles.store') }}" class="mt-5 grid gap-3 sm:grid-cols-3">@csrf<label>Code<input class="{{ $input }}" name="code" required></label><label>Name<input class="{{ $input }}" name="name" required></label><div class="self-end"><button class="{{ $button }}">Create tax profile</button></div></form>
                <form method="POST" data-tax-rate-form class="mt-5 grid gap-3 sm:grid-cols-2" onsubmit="this.action='{{ url('/pricing/tax-profiles') }}/'+this.elements.tax_profile_id.value+'/rates'">@csrf<label>Tax profile<select class="{{ $input }}" name="tax_profile_id" required>@foreach($taxProfiles->where('active', true) as $profile)<option value="{{ $profile->id }}">{{ $profile->code }}</option>@endforeach</select></label><label>Rate percentage<input class="{{ $input }}" name="rate_percent" type="number" min="0" max="100" step="0.0001" required></label><label>Effective from<input class="{{ $input }}" name="effective_from" type="date" value="{{ now()->toDateString() }}" required></label><label>Effective to<input class="{{ $input }}" name="effective_to" type="date"></label><div><button class="{{ $button }}">Add tax rate</button></div></form>
                <form method="POST" action="{{ route('pricing.tax-exemptions.store') }}" class="mt-5 grid gap-3 sm:grid-cols-2">@csrf<label>Exemption code<input class="{{ $input }}" name="code" required></label><label>Name<input class="{{ $input }}" name="name" required></label><label class="sm:col-span-2">Reason<input class="{{ $input }}" name="reason" required></label><div><button class="{{ $button }}">Create exemption</button></div></form>@endif
            </section>
            <section class="{{ $panel }}"><h2 class="text-xl font-bold">Permitted charges</h2>
                <ul class="mt-3 space-y-1">@forelse($charges as $charge)<li>{{ $charge->code }} — {{ $charge->scope }} {{ $charge->method }} {{ $charge->taxable ? '(taxable)' : '' }}</li>@empty<li>No charge definitions.</li>@endforelse</ul>
                @if($canManageCharges)<form method="POST" action="{{ route('pricing.charges.store') }}" class="mt-5 grid gap-3 sm:grid-cols-2">@csrf<label>Code<input class="{{ $input }}" name="code" required></label><label>Name<input class="{{ $input }}" name="name" required></label><label>Scope<select class="{{ $input }}" name="scope"><option value="line">Line</option><option value="document">Document</option></select></label><label>Method<select class="{{ $input }}" name="method"><option value="amount">Amount</option><option value="percentage">Percentage</option></select></label><label>Amount (minor)<input class="{{ $input }}" type="number" min="0" name="amount_minor" value="0"></label><label>Percentage<input class="{{ $input }}" type="number" min="0" max="100" step="0.0001" name="rate_percent"></label><label class="flex items-center gap-2"><input type="checkbox" name="taxable" value="1"> Taxable</label><div><button class="{{ $button }}">Create charge</button></div></form>@endif
            </section>
        </div>

        @if($canViewAudit)<section class="{{ $panel }}"><h2 class="text-xl font-bold">Recent pricing audit</h2><ul class="mt-3 space-y-1 text-sm">@forelse($auditEvents as $event)<li>{{ $event->created_at }} — {{ $event->action }} {{ $event->subject_type }} #{{ $event->subject_id }}</li>@empty<li>No pricing changes recorded.</li>@endforelse</ul></section>@endif
    </main>
</div>
@endsection
