@extends('layouts.app')
@section('title', 'Cash session #'.$session->id.' | SanCore POS')
@use('App\Shared\Support\Money')
@section('content')
@php
    $variance = $session->variance_minor;
    $varianceLabel = $variance === null ? 'Not counted' : ($variance < 0 ? 'Shortage' : ($variance > 0 ? 'Excess' : 'Balanced'));
    $recountNeeded = $session->status === 'open' && $session->counted_at !== null && (int) $session->expected_cash_minor !== $summary['expected_cash_minor'];
@endphp
<div class="app-page space-y-6">
    <nav aria-label="Breadcrumb" class="text-sm"><a class="app-link" href="{{ route('sessions.index') }}">Cash sessions</a> <span aria-hidden="true">/</span> Session #{{ $session->id }}</nav>
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow">{{ $session->register_name }} · cashier {{ $session->cashier_name }}</p>
            <h1 class="app-page-title">Session #{{ $session->id }}</h1>
            <p class="app-page-description flex flex-wrap items-center gap-2"><x-status-badge :status="$session->status" /> @if($session->variance_review_required && $session->status !== 'reconciled')<x-status-badge status="review_required" label="Manager variance review required" />@endif Opened {{ $session->opened_at }}@if($session->closed_at) · closed {{ $session->closed_at }}@endif</p>
        </div>
        <a href="{{ route('sessions.report', $session->id) }}" class="app-button-secondary">{{ $session->status === 'open' ? 'Preview closing report' : 'Closing report' }}</a>
    </header>

    <x-form-errors />

    <section aria-label="Drawer equation" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <article class="metric-card"><p class="metric-label">Opening cash</p><p class="metric-value">{{ Money::format($summary['opening_cash_minor']) }}</p><p class="metric-note">Counted at opening</p></article>
        <article class="metric-card"><p class="metric-label">Cash in</p><p class="metric-value">+{{ Money::format($summary['cash_in_minor']) }}</p><p class="metric-note">Cash sales, collections, float top-ups</p></article>
        <article class="metric-card"><p class="metric-label">Cash out</p><p class="metric-value">−{{ Money::format($summary['cash_out_minor']) }}</p><p class="metric-note">Refunds, reversals, authorised cash out</p></article>
        <article class="metric-card metric-card-primary"><p class="metric-label">Expected drawer cash</p><p class="metric-value">{{ Money::format($summary['expected_cash_minor']) }}</p><p class="metric-note">Card, bank and credit are excluded</p></article>
        <article class="metric-card"><p class="metric-label">Counted · {{ $varianceLabel }}</p><p class="metric-value">{{ $session->actual_cash_minor === null ? '—' : Money::format($session->actual_cash_minor) }}</p><p class="metric-note">Variance {{ $variance === null ? '—' : Money::format($variance) }} · review threshold {{ Money::format($threshold) }}</p></article>
    </section>

    @if($recountNeeded)
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"><strong>Recount required.</strong> Cash moved after the last count, so the drawer must be counted again before closing.</div>
    @endif

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_26rem]">
        <div class="space-y-6">
            <section class="app-panel">
                <div class="app-panel-header"><div><h2 class="app-section-title">Drawer movements</h2><p class="app-help">Every confirmed cash event in this session enters the drawer equation once.</p></div><span class="app-badge">{{ $movements->count() }} entries</span></div>
                <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Time</th><th>Type</th><th>Reference / reason</th><th>Operator</th><th class="text-right">Amount</th></tr></thead><tbody>
                    @forelse($movements as $movement)
                        <tr>
                            <td>{{ $movement->confirmed_at }}</td>
                            <td><span class="font-semibold">{{ $movement->direction === 'in' ? 'Cash in' : 'Cash out' }}</span><span class="block text-xs text-slate-500">{{ $labels[$movement->category] ?? $categories[$movement->direction][$movement->category] ?? $movement->category }}</span></td>
                            <td>{{ $movement->reference ?? '—' }}@if($movement->reason)<span class="block text-xs text-slate-500">{{ $movement->reason }}</span>@endif @if($movement->related_session_id)<span class="block text-xs">Correction for <a class="app-link" href="{{ route('sessions.show', $movement->related_session_id) }}">session #{{ $movement->related_session_id }}</a></span>@endif @if($movement->approval_id)<span class="block text-xs text-slate-500">Approval #{{ $movement->approval_id }}</span>@endif</td>
                            <td>{{ $movement->operator_name }}</td>
                            <td class="text-right font-bold {{ $movement->direction === 'in' ? 'text-emerald-700 dark:text-emerald-300' : 'text-red-700 dark:text-red-300' }}">{{ $movement->direction === 'in' ? '+' : '−' }}{{ Money::format($movement->amount_minor) }}</td>
                        </tr>
                    @empty<tr><td colspan="5"><div class="app-empty">No cash has moved through this drawer yet.</div></td></tr>@endforelse
                </tbody></table></div>
            </section>

            <section class="app-panel">
                <div class="app-panel-header"><div><h2 class="app-section-title">Excluded from the drawer</h2><p class="app-help">Recorded during this session but not counted as cash.</p></div></div>
                <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Tender</th><th class="text-right">Entries</th><th class="text-right">Amount</th></tr></thead><tbody>
                    @forelse($summary['excluded_non_cash'] as $row)
                        <tr><td>{{ $row['tender'] }}</td><td class="text-right">{{ $row['entries'] }}</td><td class="text-right">{{ Money::format($row['amount_minor']) }}</td></tr>
                    @empty<tr><td colspan="3"><div class="app-empty">No card or bank receipts in this session.</div></td></tr>@endforelse
                    @if($summary['unpaid_credit_minor'] > 0)<tr><td>Sold on account (customer credit or advances)</td><td></td><td class="text-right">{{ Money::format($summary['unpaid_credit_minor']) }}</td></tr>@endif
                </tbody></table></div>
            </section>

            <section class="app-panel">
                <div class="app-panel-header"><div><h2 class="app-section-title">Counts</h2><p class="app-help">Signed counts are kept separately for the cashier and the reviewing manager and are never overwritten.</p></div></div>
                <div class="app-table-wrap"><table class="app-table"><thead><tr><th>Time</th><th>Counted by</th><th>Role</th><th class="text-right">Expected</th><th class="text-right">Counted</th><th class="text-right">Variance</th><th>Reason</th></tr></thead><tbody>
                    @forelse($counts as $count)
                        <tr><td>{{ $count->created_at }}</td><td>{{ $count->counter_name }}</td><td>{{ ucfirst($count->count_role) }}</td><td class="text-right">{{ Money::format($count->expected_minor) }}</td><td class="text-right">{{ Money::format($count->actual_minor) }}</td><td class="text-right font-semibold">{{ Money::format($count->variance_minor) }} {{ $count->variance_minor < 0 ? '(shortage)' : ($count->variance_minor > 0 ? '(excess)' : '') }}</td><td>{{ $count->reason ?? '—' }}</td></tr>
                    @empty<tr><td colspan="7"><div class="app-empty">The drawer has not been counted.</div></td></tr>@endforelse
                </tbody></table></div>
            </section>

            <section class="app-panel">
                <div class="app-panel-header"><h2 class="app-section-title">History</h2></div>
                <ol class="divide-y divide-slate-100 text-sm dark:divide-slate-800">
                    @foreach($audit as $event)<li class="px-5 py-3"><span class="font-semibold">{{ str($event->action)->replace('_', ' ')->ucfirst() }}</span> by {{ $event->actor_name ?? 'system' }} <span class="text-slate-500">· {{ $event->created_at }}</span></li>@endforeach
                </ol>
            </section>
        </div>

        <aside class="space-y-6">
            @if($session->status === 'open' && ($isCashier || $canManageCash))
                <section class="app-panel" aria-labelledby="movement-title">
                    <div class="app-panel-header"><div><h2 id="movement-title" class="app-section-title">Record cash in or out</h2><p class="app-help">{{ $canManageCash ? 'Movements of '.Money::format($approvalThreshold).' or more need an approved exception.' : 'Cashiers need an approved exception for every non-sale movement.' }}</p></div></div>
                    <form method="POST" action="{{ route('sessions.movements.store', $session->id) }}" class="app-panel-body space-y-4">
                        @csrf
                        <fieldset><legend class="app-label">Direction</legend>
                            <div class="mt-1 flex gap-4">
                                <label class="flex items-center gap-2"><input type="radio" name="direction" value="in" @checked(old('direction', 'out') === 'in')> Cash in</label>
                                <label class="flex items-center gap-2"><input type="radio" name="direction" value="out" @checked(old('direction', 'out') === 'out')> Cash out</label>
                            </div>
                        </fieldset>
                        <div><label class="app-label" for="category">Category *</label>
                            <select id="category" name="category" required class="app-input">
                                @foreach($categories as $direction => $options)<optgroup label="{{ $direction === 'in' ? 'Cash in' : 'Cash out' }}">@foreach($options as $value => $label)<option value="{{ $value }}" @selected(old('category') === $value)>{{ $label }}</option>@endforeach</optgroup>@endforeach
                            </select>
                            <p class="app-help">The category must match the direction.</p><x-form-errors field="category" />
                        </div>
                        <div><label class="app-label" for="amount">Amount ({{ Money::currency() }}) *</label><input id="amount" name="amount" inputmode="decimal" required value="{{ old('amount') }}" class="app-input" placeholder="500.00"><x-form-errors field="amount_minor" /></div>
                        <div><label class="app-label" for="reason">Reason *</label><textarea id="reason" name="reason" required maxlength="1000" class="app-input" placeholder="Delivery float for laptop delivery to Lanka Traders">{{ old('reason') }}</textarea><x-form-errors field="reason" /></div>
                        <div><label class="app-label" for="reference">Supporting reference</label><input id="reference" name="reference" maxlength="160" value="{{ old('reference') }}" class="app-input" placeholder="Voucher or slip number"></div>
                        <div><label class="app-label" for="approval_id">Approved exception</label>
                            <select id="approval_id" name="approval_id" class="app-input">
                                <option value="">No approval</option>
                                @foreach($approvals as $approval)<option value="{{ $approval->id }}" @selected(old('approval_id') == $approval->id)>#{{ $approval->id }} · {{ $approval->amount_minor === null ? 'any amount' : Money::format($approval->amount_minor) }} · {{ str($approval->reason)->limit(40) }}</option>@endforeach
                            </select>
                            <p class="app-help">Request one from <a class="app-link" href="{{ route('approvals.index') }}">Approvals</a> using “Cash Movements Manage” with this register and the exact amount in minor units.</p>
                        </div>
                        <button class="app-button-primary w-full">Record movement</button>
                    </form>
                </section>
            @endif

            @if($session->status === 'open' && $isCashier)
                <section class="app-panel" aria-labelledby="count-title">
                    <div class="app-panel-header"><div><h2 id="count-title" class="app-section-title">Count the drawer</h2><p class="app-help">Count the physical cash. Any shortage or excess needs a reason; a variance of {{ Money::format($threshold) }} or more also needs manager review.</p></div></div>
                    <form method="POST" action="{{ route('sessions.count', $session->id) }}" class="app-panel-body space-y-4">
                        @csrf
                        <div><label class="app-label" for="actual_cash">Counted cash ({{ Money::currency() }}) *</label><input id="actual_cash" name="actual_cash" inputmode="decimal" required value="{{ old('actual_cash', $session->actual_cash_minor === null ? '' : Money::input($session->actual_cash_minor)) }}" class="app-input"><x-form-errors field="actual_cash_minor" /></div>
                        <div><label class="app-label" for="variance_reason">Variance reason</label><textarea id="variance_reason" name="variance_reason" maxlength="1000" class="app-input">{{ old('variance_reason', $session->variance_reason) }}</textarea><p class="app-help">Required when the count differs from the expected cash.</p></div>
                        <button class="app-button-secondary w-full">{{ $session->counted_at ? 'Record a recount' : 'Record count' }}</button>
                    </form>
                </section>
            @endif

            @if($session->status === 'open' && $session->counted_at && ($isCashier || $canClose) && ! $recountNeeded)
                <section class="app-panel" aria-labelledby="close-title">
                    <div class="app-panel-header"><div><h2 id="close-title" class="app-section-title">Close the session</h2><p class="app-help">Closing stops further cash postings and freezes the closing report. {{ $varianceLabel }} of {{ Money::format($variance) }}.</p></div></div>
                    <form method="POST" action="{{ route('sessions.close', $session->id) }}" class="app-panel-body" data-confirm="Close session #{{ $session->id }}? No further sales or cash movements can be posted to it.">
                        @csrf
                        <button class="app-button-primary w-full">Close session</button>
                    </form>
                </section>
            @endif

            @if($session->status === 'closed' && $canReconcile)
                <section class="app-panel" aria-labelledby="reconcile-title">
                    <div class="app-panel-header"><div><h2 id="reconcile-title" class="app-section-title">Manager reconciliation</h2><p class="app-help">The cashier's count stays on record. Enter your own count and who receives custody of the cash.</p></div></div>
                    <form method="POST" action="{{ route('sessions.reconcile', $session->id) }}" class="app-panel-body space-y-4">
                        @csrf
                        <div><label class="app-label" for="reviewed_cash">Your count ({{ Money::currency() }})</label><input id="reviewed_cash" name="reviewed_cash" inputmode="decimal" value="{{ old('reviewed_cash') }}" class="app-input"><x-form-errors field="reviewed_cash_minor" /></div>
                        <div><label class="app-label" for="handover_to">Custody handed to</label>
                            <select id="handover_to" name="handover_to" class="app-input"><option value="">Kept by reviewing manager</option>@foreach($staff as $member)<option value="{{ $member->id }}" @selected(old('handover_to') == $member->id)>{{ $member->name }}</option>@endforeach</select>
                        </div>
                        <div><label class="app-label" for="handover_reference">Safe bag or deposit reference</label><input id="handover_reference" name="handover_reference" maxlength="160" value="{{ old('handover_reference') }}" class="app-input"></div>
                        <div><label class="app-label" for="note">Reconciliation note *</label><textarea id="note" name="note" required maxlength="1000" class="app-input">{{ old('note') }}</textarea><x-form-errors field="note" /></div>
                        @if($session->variance_review_required)
                            <label class="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"><input type="checkbox" name="variance_accepted" value="1" class="mt-1" required> I reviewed the {{ strtolower($varianceLabel) }} of {{ Money::format($variance) }} and the cashier's reason: “{{ $session->variance_reason }}”.</label>
                        @endif
                        <button class="app-button-primary w-full">Reconcile and record custody</button>
                    </form>
                </section>
            @endif

            @if($session->status === 'reconciled')
                <section class="app-panel"><div class="app-panel-body">
                    <h2 class="app-section-title">Reconciled</h2>
                    <dl class="app-dl mt-3 sm:grid-cols-1 lg:grid-cols-1">
                        <div><dt>Reviewer</dt><dd>{{ $session->reviewer_name }} · {{ $session->reconciled_at }}</dd></div>
                        <div><dt>Reviewer count</dt><dd>{{ Money::format($session->reviewed_cash_minor) }}</dd></div>
                        <div><dt>Custody</dt><dd>{{ $session->custodian_name ?? $session->reviewer_name }} {{ $session->handover_reference ? '· '.$session->handover_reference : '' }}</dd></div>
                        <div><dt>Note</dt><dd>{{ $session->reconciliation_note }}</dd></div>
                    </dl>
                </div></section>
            @endif
        </aside>
    </div>
    <x-attachments type="cash_session" :id="$session->id" />
</div>
@endsection
