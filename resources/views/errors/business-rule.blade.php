@extends('layouts.app')

@section('title', 'Operation unavailable · SanCore POS')

@section('content')
    <section class="mx-auto max-w-5xl p-8">
        <h1 class="text-2xl font-bold">Operation unavailable</h1>
        <p role="alert">{{ $message }}</p>
        <a class="underline" href="{{ url('/') }}">Return to SanCore POS</a>
    </section>
@endsection
