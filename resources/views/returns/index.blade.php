@extends('layouts.app')
@section('title', 'Returns and refunds')
@section('content')
<div class="mx-auto max-w-6xl p-8"><h1 class="text-3xl font-black">Returns, refunds and exchanges</h1><p class="mt-2 text-slate-600">Inspect goods, preserve original cost and control every credit use.</p><div class="mt-8 rounded-2xl bg-white p-6 shadow-sm"><table class="w-full text-left text-sm"><tbody>@forelse($returns as $return)<tr class="border-t"><td class="py-3 font-semibold">{{ $return->number }}</td><td>{{ $return->status }}</td><td>{{ $return->reason }}</td></tr>@empty<tr><td class="py-4 text-slate-500">No customer returns yet.</td></tr>@endforelse</tbody></table></div></div>
@endsection
