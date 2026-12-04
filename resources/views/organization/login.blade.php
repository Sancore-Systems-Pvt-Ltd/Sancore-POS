@extends('layouts.app')

@section('title', 'Sign in | SanCore POS')

@section('content')
<div class="grid min-h-screen bg-white lg:grid-cols-[minmax(0,1fr)_minmax(30rem,0.72fr)]">
    <section class="relative hidden overflow-hidden bg-slate-950 p-12 text-white lg:flex lg:flex-col lg:justify-between">
        <div class="absolute -right-24 -top-24 size-80 rounded-full bg-blue-500/20 blur-3xl"></div>
        <div class="absolute -bottom-32 -left-20 size-96 rounded-full bg-blue-500/10 blur-3xl"></div>
        <a href="{{ route('about') }}" class="relative flex items-center gap-3 self-start"><span class="grid size-11 place-items-center rounded-xl bg-blue-500 text-xl font-black">S</span><span class="text-lg font-bold">SanCore POS</span></a>
        <div class="relative max-w-xl">
            <p class="text-sm font-bold uppercase tracking-[0.18em] text-blue-300">Retail operations</p>
            <h1 class="mt-4 text-5xl font-black leading-[1.05] tracking-tight">One workspace from the counter to the stockroom.</h1>
            <p class="mt-6 max-w-lg text-lg leading-8 text-slate-300">Sales, cash, stock, purchasing and controls stay connected without cluttering the work in front of your team.</p>
        </div>
        <p class="relative text-sm text-slate-500">SanCore Systems · Secure staff access</p>
    </section>

    <section class="flex items-center justify-center px-5 py-12 sm:px-10">
        <div class="w-full max-w-md">
            <a href="{{ route('about') }}" class="mb-10 flex items-center gap-3 lg:hidden"><span class="grid size-10 place-items-center rounded-xl bg-blue-500 font-black text-white">S</span><span class="font-bold text-slate-950">SanCore POS</span></a>
            <p class="app-eyebrow">Welcome back</p>
            <h2 class="mt-2 text-3xl font-black tracking-tight text-slate-950">Staff sign in</h2>
            <p class="mt-3 text-base leading-7 text-slate-600">Use your assigned business account to continue to the operations overview.</p>

            <form method="POST" action="{{ route('login.store') }}" class="mt-8 space-y-5">
                @csrf
                <label class="app-label">Email address
                    <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus placeholder="name@business.com" class="app-input">
                </label>
                <label class="app-label">Password
                    <input type="password" name="password" autocomplete="current-password" required class="app-input">
                </label>
                <div class="flex items-center justify-end"><a href="{{ route('password.request') }}" class="text-sm font-semibold text-blue-700 hover:text-blue-800 dark:text-blue-300 dark:hover:text-blue-200">Forgot password?</a></div>
                <button class="app-button-primary w-full">Sign in to workspace</button>
            </form>
            <p class="mt-8 text-center text-sm text-slate-500">Need access? Contact your business administrator.</p>
        </div>
    </section>
</div>
@endsection
