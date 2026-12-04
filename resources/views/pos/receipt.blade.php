@extends('layouts.app')
@section('title', 'Receipt '.$invoice->number)
@section('content')
<article class="mx-auto my-8 max-w-xl rounded-2xl bg-white p-8 shadow print:shadow-none">
    <header class="border-b pb-4 text-center"><h1 class="text-2xl font-black">{{ DB::table('business_settings')->where('id', 1)->value('business_name') ?: 'SanCore POS' }}</h1><p>{{ $invoice->number }}</p><p>{{ $invoice->posted_at }}</p></header>
    <table class="my-5 w-full text-sm"><tbody>@foreach($lines as $line)<tr class="border-b"><td class="py-2">{{ $line->description }} × {{ rtrim(rtrim($line->quantity, '0'), '.') }}</td><td class="py-2 text-right">{{ $line->total_minor }}</td></tr>@endforeach</tbody></table>
    <dl class="grid grid-cols-2 gap-2 text-sm"><dt>Subtotal</dt><dd class="text-right">{{ $invoice->subtotal_minor }}</dd><dt>Discount</dt><dd class="text-right">{{ $invoice->discount_minor }}</dd><dt>Tax</dt><dd class="text-right">{{ $invoice->tax_minor }}</dd><dt class="font-bold">Total</dt><dd class="text-right font-bold">{{ $invoice->total_minor }} {{ $invoice->currency }}</dd></dl>
    <div class="mt-5 border-t pt-4 text-sm">@foreach($tenders as $tender)<p>{{ $tender->name }}: {{ $tender->received_minor }} @if($tender->change_minor) (change {{ $tender->change_minor }}) @endif</p>@endforeach</div>
    <button onclick="window.print()" class="mt-6 w-full rounded-xl bg-slate-950 px-4 py-3 font-semibold text-white print:hidden">Print receipt</button>
</article>
@endsection
