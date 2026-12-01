@extends('layouts.app')

@section('title', 'Catalogue | SanCore POS')

@section('content')
<div id="catalogue-app"
     data-bootstrap='@json($catalogueBootstrap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)'>
    <div class="mx-auto max-w-7xl px-6 py-10">
        <p>Loading catalogue…</p>
    </div>
</div>
@endsection
