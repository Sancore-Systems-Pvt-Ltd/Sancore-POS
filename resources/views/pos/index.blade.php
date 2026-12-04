@extends('layouts.app')
@section('title', 'Counter POS | SanCore POS')
@section('content')
<div class="app-page space-y-5">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Counter POS</h1><p class="app-page-description">Scan items, confirm availability and complete the sale without leaving the counter.</p></div>
        @can('sessions.view')<a href="{{ route('sessions.index') }}" class="app-button-secondary">Cash sessions</a>@endcan
    </header>
    <div id="pos-app" data-bootstrap='@json($bootstrap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)'></div>
</div>
@endsection
