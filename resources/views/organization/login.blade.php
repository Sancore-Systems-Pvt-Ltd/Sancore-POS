@extends('layouts.app')

@section('title', 'Sign in | SanCore POS')

@section('content')
<div class="mx-auto flex min-h-[80vh] max-w-md items-center px-6 py-12">
    <section class="w-full rounded-xl border border-gray-200 bg-white p-8 shadow-sm">
        <p class="text-sm font-medium text-gray-600">SanCore POS</p>
        <h1 class="mt-2 text-2xl font-semibold text-gray-900">Staff sign in</h1>

        <form method="POST" action="{{ route('login.store') }}" class="mt-6 space-y-5">
            @csrf
            <label class="block">
                <span class="text-sm font-medium text-gray-900">Email</span>
                <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>

            <label class="block">
                <span class="text-sm font-medium text-gray-900">Password</span>
                <input type="password" name="password" autocomplete="current-password" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>

            <button class="w-full rounded-md bg-gray-900 px-4 py-2.5 font-semibold text-white hover:bg-gray-700">
                Sign in
            </button>
        </form>
        <a href="{{ route('password.request') }}" class="mt-5 inline-block text-sm text-gray-700 underline">Forgot password?</a>
        <a href="{{ url('/') }}" class="mt-5 inline-block text-sm text-gray-700 underline">Back to home</a>
    </section>
</div>
@endsection
