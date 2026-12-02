@extends('layouts.app')

@section('title', 'SanCore POS | Retail point of sale')

@push('head')
    <meta name="description" content="Explore the SanCore POS roadmap, compare proposed retail subscription plans, and sign in to business setup.">
@endpush

@section('content')
@php
    $container = 'mx-auto w-full max-w-[84rem] px-6 sm:px-10 lg:px-14';
    $primary = 'inline-flex min-h-12 items-center justify-center rounded-md bg-orange-700 px-5 py-3 font-semibold text-white transition-colors hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-orange-700';
    $outline = 'inline-flex min-h-12 items-center justify-center rounded-md border border-stone-400 px-5 py-3 font-semibold text-stone-950 transition-colors hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-orange-700';
    $salesEmail = 'support@sancoresystems.com';
    if (auth()->user()?->can('purchasing.view')) {
        $accountUrl = route('purchasing.index');
        $accountLabel = 'Open purchasing';
    } elseif (auth()->user()?->can('catalogue.view')) {
        $accountUrl = route('catalogue.index');
        $accountLabel = 'Open catalogue';
    } elseif (auth()->user()?->can('manage-organization')) {
        $accountUrl = route('organization.show');
        $accountLabel = 'Open setup';
    } elseif (auth()->user()?->can('post-setup-sale')) {
        $accountUrl = route('setup-sales.show');
        $accountLabel = 'Open sales';
    } elseif (auth()->check()) {
        $accountUrl = route('approvals.index');
        $accountLabel = 'My account';
    } else {
        $accountUrl = route('login');
        $accountLabel = 'Sign in';
    }
    $features = [
        ['Point of sale', 'Ring up in-store sales, manage cash sessions, and handle receipts and returns.'],
        ['Inventory & purchasing', 'Build an item catalogue, receive stock from suppliers, and track stock movements and counts.'],
        ['Reporting & controls', 'Review sales and stock reports, set staff permissions, and trace important changes through audit history.'],
    ];
    $plans = [
        ['Starter', 'For a single shop starting with one checkout.', ['Counter sales and receipts', 'Product catalogue', 'Basic sales reporting']],
        ['Retail', 'For stores that need to track stock and purchasing.', ['Everything proposed for Starter', 'Purchasing and supplier records', 'Stock counts and inventory reporting']],
        ['Multi-store', 'For teams managing several stores or registers.', ['Everything proposed for Retail', 'Multiple locations and registers', 'Location access and consolidated reporting']],
    ];
@endphp

<div class="bg-stone-50 font-sans text-stone-950">
    <header class="border-b border-stone-200 bg-white">
        <div class="{{ $container }} flex min-h-20 flex-wrap items-center justify-between gap-x-6 gap-y-3 py-3">
            <a href="{{ url('/') }}" class="flex items-center gap-3 text-lg font-bold tracking-tight">
                <span aria-hidden="true" class="grid size-9 place-items-center rounded-md bg-orange-700 text-base text-white">S</span>
                SanCore POS
            </a>
            <nav aria-label="Main navigation" class="order-last flex w-full gap-6 border-t border-stone-100 pt-3 text-sm font-semibold sm:order-none sm:w-auto sm:border-0 sm:pt-0">
                <a href="#features" class="hover:text-orange-800">Features</a>
                <a href="#plans" class="hover:text-orange-800">Plans</a>
                <a href="#faq" class="hover:text-orange-800">FAQ</a>
            </nav>
            <a href="{{ $accountUrl }}" class="rounded-md border border-stone-300 px-4 py-2 text-sm font-semibold hover:bg-stone-100">{{ $accountLabel }}</a>
        </div>
    </header>

    <section class="{{ $container }} grid items-center gap-10 py-12 sm:py-16 lg:grid-cols-[0.9fr_1.1fr] lg:gap-14 lg:py-20">
        <div>
            <p class="mb-4 text-sm font-bold tracking-widest text-orange-800 uppercase">Retail point of sale</p>
            <h1 class="max-w-xl text-5xl leading-[1.02] font-black tracking-[-0.055em] sm:text-6xl xl:text-7xl">
                From the checkout to the stockroom.
            </h1>
            <p class="mt-6 max-w-lg text-lg leading-relaxed text-stone-700">
                SanCore POS is being built for retailers who want to manage sales, inventory, and store operations in one place.
            </p>
            <div class="mt-8 flex flex-wrap gap-3">
                <a href="#plans" class="{{ $primary }}">Explore plans</a>
                <a href="#features" class="{{ $outline }}">See features</a>
            </div>
        </div>
        <figure class="overflow-hidden rounded-2xl bg-stone-200">
            <img src="{{ asset('images/retail-counter.webp') }}" alt="Store associate working behind a retail counter"
                 width="1450" height="1120" fetchpriority="high" class="aspect-[1.3] w-full object-cover">
        </figure>
    </section>

    <section id="features" aria-labelledby="features-heading" class="scroll-mt-8 bg-stone-950 text-white">
        <div class="{{ $container }} py-14 sm:py-20">
            <p class="text-sm font-bold tracking-widest text-orange-300 uppercase">Product roadmap</p>
            <h2 id="features-heading" class="mt-3 max-w-2xl text-3xl font-bold tracking-tight sm:text-5xl">What we’re building for retail</h2>
            <div class="mt-9 grid gap-6 md:grid-cols-3">
                @foreach ($features as [$name, $description])
                    <article class="border-t border-stone-600 pt-5">
                        <h3 class="text-xl font-semibold">{{ $name }}</h3>
                        <p class="mt-3 max-w-sm leading-relaxed text-stone-300">{{ $description }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    <section aria-labelledby="setup-heading" class="{{ $container }} grid items-center gap-8 py-14 sm:py-20 lg:grid-cols-2 lg:gap-16">
        <img src="{{ asset('images/retail-interior.webp') }}" alt="Inside a boutique with clothing on display"
             width="1050" height="850" loading="lazy" class="aspect-[1.55] w-full rounded-2xl bg-stone-200 object-cover">
        <div>
            <p class="text-sm font-bold tracking-widest text-orange-800 uppercase">Available now</p>
            <h2 id="setup-heading" class="mt-3 text-3xl font-bold tracking-tight sm:text-5xl">Set up your first store</h2>
            <p class="mt-5 max-w-lg text-lg leading-relaxed text-stone-700">Business setup is available to existing administrators. Add your business details, choose a currency and time zone, then create your locations and registers.</p>
            <a href="{{ $accountUrl }}" class="{{ $outline }} mt-6">{{ $accountLabel }}</a>
        </div>
    </section>

    <section id="plans" aria-labelledby="plans-heading" class="scroll-mt-8 border-y border-stone-200 bg-white">
        <div class="{{ $container }} py-14 sm:py-20">
            <h2 id="plans-heading" class="text-3xl font-bold tracking-tight sm:text-5xl">Subscription plans</h2>
            <p class="mt-4 max-w-2xl text-lg text-stone-700">Compare proposed plans by store size. Pricing and availability are yet to be confirmed.</p>
            <div class="mt-8 grid gap-5 md:grid-cols-3">
                @foreach ($plans as [$name, $description, $inclusions])
                    <article class="flex flex-col rounded-2xl border border-stone-300 bg-stone-50 p-6 sm:p-7">
                        <h3 class="text-2xl font-bold tracking-tight">{{ $name }}</h3>
                        <p class="mt-3 text-stone-700">{{ $description }}</p>
                        <ul class="mt-6 list-disc space-y-2 border-t border-stone-200 pt-5 pl-5">
                            @foreach ($inclusions as $inclusion)
                                <li>{{ $inclusion }}</li>
                            @endforeach
                        </ul>
                        <div class="mt-auto pt-7">
                            <a href="mailto:{{ $salesEmail }}?subject={{ rawurlencode('SanCore POS ' . $name . ' plan enquiry') }}"
                               class="{{ $outline }} w-full">Ask about {{ $name }}</a>
                        </div>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    <section id="faq" aria-labelledby="faq-heading" class="{{ $container }} grid scroll-mt-8 gap-6 py-14 sm:py-20 lg:grid-cols-[1fr_2fr]">
        <h2 id="faq-heading" class="text-3xl font-bold tracking-tight sm:text-4xl">Frequently asked questions</h2>
        <div class="divide-y divide-stone-300 border-y border-stone-300">
            <details class="py-4">
                <summary class="cursor-pointer font-semibold">Can I subscribe now?</summary>
                <p class="mt-3 text-stone-700">Subscriptions are still being planned. Use the enquiry links above to ask about a plan.</p>
            </details>
            <details class="py-4">
                <summary class="cursor-pointer font-semibold">Can I configure more than one location?</summary>
                <p class="mt-3 text-stone-700">Yes. An administrator can already create locations and registers in business setup. Multi-store reporting and staff access controls are planned.</p>
            </details>
            <details class="py-4">
                <summary class="cursor-pointer font-semibold">How do I access business setup?</summary>
                <p class="mt-3 text-stone-700">Select Sign in and use your existing setup administrator account.</p>
            </details>
        </div>
    </section>

    <footer class="border-t border-stone-200 bg-white">
        <div class="{{ $container }} flex flex-wrap items-center justify-between gap-4 py-7 text-sm text-stone-700">
            <p class="font-semibold text-stone-950">SanCore POS by SanCore Systems</p>
            <div class="flex flex-wrap gap-4">
                <a href="mailto:{{ $salesEmail }}" class="underline">Contact</a>
                <a href="https://unsplash.com/photos/7H9BVqI739w" class="underline">Counter photo</a>
                <a href="https://unsplash.com/photos/Ws0skj_Zzrg" class="underline">Store photo</a>
            </div>
        </div>
    </footer>
</div>
@endsection
