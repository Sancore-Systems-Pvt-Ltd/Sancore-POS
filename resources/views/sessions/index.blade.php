@extends('layouts.app')
@section('title', 'Cash sessions')
@section('content')
<div class="mx-auto max-w-6xl p-8"><h1 class="text-3xl font-black">Cash sessions and closing</h1><p class="mt-2 text-slate-600">Opening custody, confirmed cash movements, signed counts and manager reconciliation.</p><div class="mt-8 rounded-2xl bg-white p-6 shadow-sm"><table class="w-full text-left text-sm"><tbody>@forelse($sessions as $session)<tr class="border-t"><td class="py-3 font-semibold">Session #{{ $session->id }}</td><td>{{ $session->status }}</td><td>Opening {{ $session->opening_cash_minor }}</td><td>Variance {{ $session->variance_minor ?? '—' }}</td></tr>@empty<tr><td class="py-4 text-slate-500">No cash sessions yet.</td></tr>@endforelse</tbody></table></div></div>
@endsection
