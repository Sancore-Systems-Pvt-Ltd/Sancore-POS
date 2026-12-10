@extends('layouts.app')
@section('title', 'Counter POS | SanCore POS')
@section('content')
<div class="app-page pos-page space-y-5">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Sales</p><h1 class="app-page-title">Counter POS</h1><p class="app-page-description">Scan items, confirm availability and complete the sale without leaving the counter.</p></div>
        <div class="flex flex-wrap gap-2">
            <button type="button" data-full-view-toggle aria-pressed="false" class="app-button-secondary" title="Hide the sidebar and fill the screen. Press Esc to leave.">
                <svg class="mr-2 size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span data-full-view-label>Full view</span>
            </button>
            @can('sessions.view')<a href="{{ route('sessions.index') }}" class="app-button-secondary">Cash sessions</a>@endcan
        </div>
    </header>
    <div id="pos-app" data-bootstrap='@json($bootstrap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)'></div>
</div>
@endsection
