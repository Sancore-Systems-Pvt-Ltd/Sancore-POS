@extends('layouts.app')
@section('title', 'Inventory control')
@section('content')
<div class="mx-auto max-w-7xl p-8"><h1 class="text-3xl font-black">Stock ledger, serials and counts</h1><p class="mt-2 text-slate-600">{{ $location?->name ?? 'No active location' }} — on hand, reserved and available are shown separately.</p><div class="mt-8 overflow-x-auto rounded-2xl bg-white p-6 shadow-sm"><table class="w-full text-left text-sm"><thead><tr><th class="pb-3">SKU</th><th>Item</th><th>On hand</th><th>Reserved</th><th>Available</th></tr></thead><tbody>@foreach($balances as $row)<tr class="border-t"><td class="py-3 font-semibold">{{ $row->sku }}</td><td>{{ $row->name }}</td><td>{{ $row->on_hand }}</td><td>{{ $row->reserved }}</td><td>{{ $row->available }}</td></tr>@endforeach</tbody></table></div></div>
@endsection
