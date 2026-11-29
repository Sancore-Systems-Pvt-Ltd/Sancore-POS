@extends('layouts.app')

@section('title', 'Reset password | SanCore POS')

@section('content')
<div class="mx-auto flex min-h-[80vh] max-w-md items-center px-6 py-12">
    <section class="w-full rounded-xl border border-gray-200 bg-white p-8 shadow-sm">
        <h1 class="text-2xl font-semibold text-gray-900">Reset password</h1>
        <p class="mt-2 text-sm text-gray-700">Enter your staff email address. The response will not disclose whether an account exists.</p>

        <form method="POST" action="{{ route('password.email') }}" class="mt-6 space-y-5">
            @csrf
            <label class="block">
                <span class="text-sm font-medium text-gray-900">Email</span>
                <input type="email" name="email" value="{{ old('email') }}" autocomplete="email" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>
            <button class="w-full rounded-md bg-gray-900 px-4 py-2.5 font-semibold text-white hover:bg-gray-700">
                Send reset link
            </button>
        </form>
        <a href="{{ route('login') }}" class="mt-5 inline-block text-sm text-gray-700 underline">Back to sign in</a>
    </section>
</div>
@endsection
