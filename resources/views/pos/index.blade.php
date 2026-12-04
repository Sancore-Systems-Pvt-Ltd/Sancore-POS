@extends('layouts.app')
@section('title', 'Counter POS')
@section('content')
<div class="mx-auto max-w-7xl p-6 lg:p-8">
    <div class="mb-6"><p class="text-sm font-semibold uppercase tracking-widest text-orange-600">Sales</p><h1 class="text-3xl font-black">Counter POS</h1><p class="mt-2 text-slate-600">Scan, hold, revalidate and complete an atomic sale.</p></div>
    <div id="pos-app" data-bootstrap='@json($bootstrap)'></div>
</div>
@endsection
