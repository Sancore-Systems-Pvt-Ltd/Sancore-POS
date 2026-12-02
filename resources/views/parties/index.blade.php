@extends('layouts.app')

@section('title', 'Customers and suppliers')

@section('content')
<header class="border-b border-gray-200 bg-white">
    <div class="mx-auto flex max-w-5xl items-center justify-between px-6 py-5">
        <div><p class="text-xs font-bold uppercase tracking-widest text-primary-dark">Accounts</p><h1 class="text-2xl font-bold">Customers and suppliers</h1></div>
        <nav class="flex gap-2"><a class="rounded border border-gray-300 px-4 py-2" href="{{ route('pricing.index') }}">Pricing</a><a class="rounded border border-gray-300 px-4 py-2" href="/">Home</a></nav>
    </div>
</header>

<div class="mx-auto max-w-5xl space-y-5 px-6 py-6">
    <section class="rounded-xl border border-gray-200 bg-white p-5">
        <form class="flex gap-3" method="get"><label class="grow font-medium">Search name, account, supplier code, phone, or email<input class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="search" value="{{ request('search') }}"></label><button class="self-end rounded bg-primary px-4 py-2 font-semibold text-white">Search</button></form>
    </section>

    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <table class="w-full text-left"><thead class="bg-gray-50 text-sm uppercase"><tr><th class="p-3">Party</th><th>Customer account</th><th>Supplier code</th><th>Status</th><th></th></tr></thead>
            <tbody>@forelse($parties as $party)<tr class="border-t border-gray-200"><td class="p-3"><strong>{{ $party->display_name }}</strong><br><small>{{ ucfirst($party->type) }}</small></td><td>{{ $party->customer_accounts ?: '—' }}</td><td>{{ $party->supplier_codes ?: '—' }}</td><td>{{ $party->active ? 'Active' : 'Inactive' }}</td><td><a class="text-primary-dark underline" href="{{ route('parties.index', ['party' => $party->id]) }}">Manage</a></td></tr>@empty<tr><td class="p-4" colspan="5">No party records found.</td></tr>@endforelse</tbody>
        </table>
    </section>

    @if($canManageCustomers)
    <section class="rounded-xl border border-gray-200 bg-white p-5">
        <h2 class="mb-3 text-xl font-bold">Add a person or business</h2>
        <form method="post" action="{{ route('parties.store') }}" class="grid gap-3 md:grid-cols-2">@csrf
            <label>Type<select class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="type"><option value="individual">Individual</option><option value="business">Business</option></select></label>
            <label>Display name<input required maxlength="160" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="display_name"></label>
            <label>Legal name (optional)<input maxlength="200" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="legal_name"></label>
            <label>Contact type<select class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="contacts[0][type]"><option value="phone">Phone</option><option value="email">Email</option><option value="other">Other</option></select></label>
            <label>Phone or email<input required maxlength="190" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="contacts[0][value]"></label>
            <label class="flex items-center gap-2 self-end"><input type="checkbox" name="acknowledge_duplicates" value="1"> I reviewed possible duplicate records and want a separate record</label>
            <div class="md:col-span-2"><button class="rounded bg-primary px-4 py-2 font-semibold text-white">Create party</button></div>
        </form>
        <p class="mt-2 text-sm text-gray-600">If the same name, phone, or email already exists, the system warns you first and never merges records automatically.</p>
    </section>
    @endif

    @if($selected)
    <section class="rounded-xl border border-gray-200 bg-white p-5">
        <div class="flex justify-between"><div><p class="text-sm uppercase text-gray-500">Selected party</p><h2 class="text-xl font-bold">{{ $selected->display_name }}</h2></div>
            @if($canManageCustomers)<form method="post" action="{{ route('parties.status', $selected->id) }}">@csrf @method('PATCH')<input type="hidden" name="active" value="{{ $selected->active ? 0 : 1 }}"><button class="text-primary-dark underline">{{ $selected->active ? 'Deactivate' : 'Activate' }}</button></form>@endif
        </div>
        <div class="mt-4 grid gap-4 md:grid-cols-2"><div><h3 class="font-bold">Contacts</h3>@forelse($selected->contacts as $contact)<p>{{ ucfirst($contact->type) }}: {{ $contact->value }}</p>@empty<p>None recorded.</p>@endforelse</div><div><h3 class="font-bold">Addresses</h3>@forelse($selected->addresses as $address)<p>{{ ucfirst($address->type) }}: {{ $address->line_1 }} {{ $address->city }}</p>@empty<p>None recorded.</p>@endforelse</div></div>
    </section>

    <div class="grid gap-5 md:grid-cols-2">
        @if($canManageCustomers)<section class="rounded-xl border border-gray-200 bg-white p-5"><h2 class="mb-3 text-xl font-bold">Add customer account</h2><form method="post" action="{{ route('parties.customers.store', $selected->id) }}" class="space-y-3">@csrf<label class="block">Account number<input required class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="account_number"></label><label class="block">Payment due in days<input required type="number" min="0" value="0" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="terms_days"></label><button class="rounded bg-primary px-4 py-2 font-semibold text-white">Add customer</button></form></section>@endif
        @if($canManageSuppliers)<section class="rounded-xl border border-gray-200 bg-white p-5"><h2 class="mb-3 text-xl font-bold">Add supplier account</h2><form method="post" action="{{ route('parties.suppliers.store', $selected->id) }}" class="space-y-3">@csrf<label class="block">Supplier code<input required class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="code"></label><label class="block">Payment due in days<input required type="number" min="0" value="0" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="payment_terms_days"></label><label class="block">Tax reference<input class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="tax_reference"></label><button class="rounded bg-primary px-4 py-2 font-semibold text-white">Add supplier</button></form></section>@endif
    </div>

    @foreach($selected->customers as $customer)
    <section class="rounded-xl border border-gray-200 bg-white p-5"><h2 class="text-xl font-bold">Customer {{ $customer->account_number }}</h2>
        @if($canManageCredit)<form method="post" action="{{ route('parties.credit-policies.store', $customer->id) }}" class="mt-3 grid gap-3 md:grid-cols-3">@csrf<label class="flex items-center gap-2"><input type="checkbox" name="eligible" value="1"> Credit eligible</label><label>Limit (minor units)<input required type="number" min="0" value="0" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="credit_limit_minor"></label><label>Due period days<input required type="number" min="0" value="30" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="due_period_days"></label><label class="flex items-center gap-2"><input type="checkbox" name="on_hold" value="1"> Put on hold</label><label>Hold reason<input class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="hold_reason"></label><label>Effective from<input required type="date" value="{{ now()->toDateString() }}" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" name="effective_from"></label><div><button class="rounded bg-primary px-4 py-2 font-semibold text-white">Save credit policy</button></div></form>@endif
        @if($canAssignPrices && $priceLists->isNotEmpty())<form method="post" action="{{ route('parties.price-lists.store', $customer->id) }}" class="mt-4 flex gap-3">@csrf<select name="price_list_id" class="rounded border border-gray-300 px-3 py-2">@foreach($priceLists as $list)<option value="{{ $list->id }}">{{ $list->name }}</option>@endforeach</select><input type="date" name="effective_from" value="{{ now()->toDateString() }}" class="rounded border border-gray-300 px-3 py-2"><button class="rounded bg-primary px-4 py-2 font-semibold text-white">Assign price list</button></form>@endif
    </section>
    @endforeach

    @if($receivableStatements !== null || $payableStatements !== null)<section class="rounded-xl border border-gray-200 bg-white p-5"><div class="flex items-end justify-between"><h2 class="text-xl font-bold">As-of statements</h2><form method="get"><input type="hidden" name="party" value="{{ $selected->id }}"><label>As of <input type="date" name="as_of" value="{{ request('as_of', now()->toDateString()) }}" class="rounded border border-gray-300 px-3 py-2"></label><button class="rounded border border-gray-300 px-3 py-2">Refresh</button></form></div>
        @foreach($receivableStatements ?? [] as $statement)<h3 class="mt-4 font-bold">Customer receivable balance: {{ $statement['balance_minor'] }} minor units</h3><p>Unused credits/advances: {{ $statement['unused_credit_minor'] }}</p>@endforeach
        @foreach($payableStatements ?? [] as $statement)<h3 class="mt-4 font-bold">Supplier payable balance: {{ $statement['balance_minor'] }} minor units</h3><p>Unused credits/advances: {{ $statement['unused_credit_minor'] }}</p>@endforeach
        <p class="mt-2 text-sm text-gray-600">Customer receivables and supplier payables stay separate, even when this party has both roles.</p>
    </section>@endif
    @endif

    @if($duplicateWarnings->isNotEmpty())<section class="rounded-xl border border-amber-300 bg-amber-50 p-5"><h2 class="font-bold">Duplicate-review history</h2>@foreach($duplicateWarnings as $warning)<p>{{ $warning->party_name ?? 'New record' }} / {{ $warning->candidate_name }} — {{ $warning->status }}</p>@endforeach</section>@endif
</div>
@endsection
