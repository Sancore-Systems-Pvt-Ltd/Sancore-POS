@props(['status', 'label' => null])
@php
    $value = (string) $status;
    $tone = match ($value) {
        'open', 'active', 'confirmed', 'approved', 'posted', 'recorded', 'paid', 'reconciled', 'fulfilled', 'dispatched',
        'sellable', 'matched', 'final', 'in_stock', 'complete', 'within_threshold' => 'success',
        'draft', 'held', 'requested', 'pending', 'counted', 'partially_paid', 'partially_fulfilled', 'partially_received',
        'provisional', 'quarantined', 'review_required', 'low_stock', 'packed', 'partial' => 'warning',
        'cancelled', 'reversed', 'failed', 'overdue', 'unpaid', 'damaged', 'rejected', 'shortage', 'out_of_stock',
        'closed_period', 'abandoned', 'written_off' => 'danger',
        'closed', 'converted', 'consumed', 'released', 'reversal', 'excess', 'voided' => 'info',
        default => 'neutral',
    };
    $icon = ['success' => '✓', 'warning' => '!', 'danger' => '✕', 'info' => 'i', 'neutral' => '•'][$tone];
@endphp
<span {{ $attributes->class(['status-badge', 'status-badge-'.$tone]) }}><span aria-hidden="true">{{ $icon }}</span>{{ $label ?? str($value)->replace('_', ' ')->ucfirst() }}</span>
