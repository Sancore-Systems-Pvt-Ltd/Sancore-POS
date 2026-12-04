@extends('layouts.app')
@section('title', 'Sales orders and dispatch')
@section('content')
<div class="mx-auto max-w-7xl p-8"><h1 class="text-3xl font-black">Sales orders, invoices and dispatch</h1><p class="mt-2 text-slate-600">Reservations, invoicing and physical fulfillment remain independently traceable.</p>
@foreach(['Orders' => $orders, 'Invoices' => $invoices, 'Dispatches' => $fulfillments] as $label => $rows)<section class="mt-8 rounded-2xl bg-white p-6 shadow-sm"><h2 class="text-xl font-bold">{{ $label }}</h2><div class="mt-4 overflow-x-auto"><table class="w-full text-left text-sm"><tbody>@forelse($rows as $row)<tr class="border-t"><td class="py-3 font-semibold">{{ $row->number ?? 'Draft #'.$row->id }}</td><td>{{ $row->status }}</td><td class="text-right">{{ $row->created_at }}</td></tr>@empty<tr><td class="py-4 text-slate-500">No records yet.</td></tr>@endforelse</tbody></table></div></section>@endforeach</div>
@endsection
