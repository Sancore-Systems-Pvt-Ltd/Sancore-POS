@extends('layouts.app')

@section('title', 'Choose password | SanCore POS')

@section('content')
<div class="mx-auto flex min-h-[80vh] max-w-md items-center px-6 py-12">
    <section class="w-full rounded-xl border border-gray-200 bg-white p-8 shadow-sm">
        <h1 class="text-2xl font-semibold text-gray-900">Choose a new password</h1>

        <form method="POST" action="{{ route('password.store') }}" class="mt-6 space-y-5">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <label class="block">
                <span class="text-sm font-medium text-gray-900">Email</span>
                <input type="email" name="email" value="{{ old('email', $email) }}" autocomplete="username" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-900">New password</span>
                <input type="password" name="password" autocomplete="new-password" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>
            <label class="block">
                <span class="text-sm font-medium text-gray-900">Confirm password</span>
                <input type="password" name="password_confirmation" autocomplete="new-password" required
                       class="mt-1 block w-full rounded-md border border-gray-400 px-3 py-2">
            </label>
            <button class="w-full rounded-md bg-gray-900 px-4 py-2.5 font-semibold text-white hover:bg-gray-700">
                Save password
            </button>
        </form>
    </section>
</div>
@endsection
