@extends('layouts.app')
@section('title', 'Stock valuation')
@section('content')
<div class="mx-auto max-w-5xl p-8"><h1 class="text-3xl font-black">FIFO costing and stock value</h1><p class="mt-2 text-slate-600">Remaining receipt, opening and adjustment layers are valued exactly.</p><div class="mt-8 grid gap-4 sm:grid-cols-2">@foreach($locations as $location)<article class="rounded-2xl bg-white p-6 shadow-sm"><h2 class="font-bold">{{ $location->name }}</h2><p class="mt-3 text-3xl font-black">{{ $location->inventory_value_minor }}</p><p class="text-sm text-slate-500">minor currency units</p></article>@endforeach</div></div>
@endsection
