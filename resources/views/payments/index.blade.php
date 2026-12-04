@extends('layouts.app')
@section('title', 'Customer payments')
@section('content')
<div class="mx-auto max-w-6xl p-8"><h1 class="text-3xl font-black">Customer collections and payments</h1><p class="mt-2 text-slate-600">Recorded money, allocations and unused advances remain separate.</p><div class="mt-8 rounded-2xl bg-white p-6 shadow-sm"><table class="w-full text-left text-sm"><tbody>@forelse($payments as $payment)<tr class="border-t"><td class="py-3 font-semibold">{{ $payment->number }}</td><td>{{ $payment->status }}</td><td>{{ $payment->amount_minor }} {{ $payment->currency }}</td></tr>@empty<tr><td class="py-4 text-slate-500">No customer payments yet.</td></tr>@endforelse</tbody></table></div></div>
@endsection
