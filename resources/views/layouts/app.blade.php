<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'SanCore POS')</title>
    <script>
        (() => {
            try {
                const preference = localStorage.getItem('sancore-theme') || 'system';
                const dark = preference === 'dark' || (preference === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.dataset.theme = preference;
                document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
                if (localStorage.getItem('sancore-sidebar') === 'collapsed') document.documentElement.dataset.sidebar = 'collapsed';
            } catch (_) {}
        })();
    </script>
    @stack('head')
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
</head>

<body class="min-h-screen bg-slate-50 text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
@php
    $user = auth()->user();
    $notificationCount = $user ? app(\App\Domain\Administration\Services\NotificationCenter::class)->count($user) : 0;
    $groups = [
        ['label' => 'Workspace', 'items' => [
            ['label' => 'Overview', 'route' => 'home', 'mark' => 'OV', 'visible' => true],
            ['label' => 'Reports', 'route' => 'reports.index', 'mark' => 'RP', 'visible' => $user?->can('reports.view')],
            ['label' => 'Notifications', 'route' => 'notifications.index', 'mark' => 'NT', 'visible' => true, 'badge' => $notificationCount],
        ]],
        ['label' => 'Sales', 'items' => [
            ['label' => 'Counter POS', 'route' => 'pos.index', 'mark' => 'POS', 'visible' => $user?->can('pos.view')],
            ['label' => 'Sales orders', 'route' => 'sales.index', 'mark' => 'SO', 'visible' => $user?->can('sales.view')],
            ['label' => 'Returns', 'route' => 'returns.index', 'mark' => 'RT', 'visible' => $user?->can('returns.view')],
            ['label' => 'Customers', 'route' => 'customers.index', 'mark' => 'CU', 'visible' => $user?->can('parties.view')],
            ['label' => 'Customer payments', 'route' => 'payments.index', 'mark' => 'PY', 'visible' => $user?->can('payments.view')],
            ['label' => 'Cash sessions', 'route' => 'sessions.index', 'mark' => 'CS', 'visible' => $user?->can('sessions.view')],
        ]],
        ['label' => 'Stock & supply', 'items' => [
            ['label' => 'Inventory', 'route' => 'inventory.index', 'mark' => 'IN', 'visible' => $user?->can('inventory.view')],
            ['label' => 'Catalogue', 'route' => 'catalogue.index', 'mark' => 'CA', 'visible' => $user?->can('catalogue.view')],
            ['label' => 'Stickers', 'route' => 'stickers.index', 'mark' => 'ST', 'visible' => $user?->can('catalogue.stickers.print')],
            ['label' => 'Purchasing', 'route' => 'purchasing.index', 'mark' => 'PO', 'visible' => $user?->can('purchasing.view')],
            ['label' => 'Supplier billing', 'route' => 'billing.index', 'mark' => 'BI', 'visible' => $user?->can('billing.view')],
            ['label' => 'Valuation', 'route' => 'valuation.index', 'mark' => 'VA', 'visible' => $user?->can('valuation.view')],
        ]],
        ['label' => 'Relationships', 'items' => [
            ['label' => 'Customers & suppliers', 'route' => 'parties.index', 'mark' => 'CO', 'visible' => $user?->can('parties.view')],
            ['label' => 'Approvals', 'route' => 'approvals.index', 'mark' => 'AP', 'visible' => $user?->can('approvals.request') || $user?->can('approvals.decide')],
        ]],
    ];
    $settingsItems = [
        ['label' => 'Connected devices', 'route' => 'pos.devices', 'mark' => 'DV', 'visible' => $user?->can('pos.view')],
        ['label' => 'Business setup', 'route' => 'organization.show', 'mark' => 'BU', 'visible' => $user?->can('manage-organization')],
        ['label' => 'Pricing & tax', 'route' => 'pricing.index', 'mark' => 'PR', 'visible' => $user?->can('pricing.view')],
        ['label' => 'Team & access', 'route' => 'identity.index', 'mark' => 'TM', 'visible' => $user?->can('identity.users.view')],
        ['label' => 'Setup verification', 'route' => 'setup-sales.show', 'mark' => 'SV', 'visible' => $user?->can('sales.setup.view')],
        ['label' => 'Data import & export', 'route' => 'data.index', 'mark' => 'DT', 'visible' => $user?->can('manage-organization') || $user?->can('protected_data.export')],
        ['label' => 'Two-factor auth', 'route' => 'identity.two-factor.show', 'mark' => '2F', 'visible' => true],
        ['label' => 'Audit log', 'route' => 'audit.index', 'mark' => 'AU', 'visible' => $user?->can('identity.audit.view')],
    ];
    $settingsVisible = collect($settingsItems)->contains('visible', true);
    $settingsActive = request()->routeIs('pos.devices', 'organization.*', 'pricing.*', 'identity.*', 'setup-sales.*', 'data.*', 'audit.*');
    $current = collect($groups)->flatMap(fn ($group) => collect($group['items'])->map(fn ($item) => $item + ['group' => $group['label']]))
        ->concat(collect($settingsItems)->map(fn ($item) => $item + ['group' => 'Settings']))
        ->first(fn ($item) => request()->routeIs(in_array($item['route'], ['home', 'pos.index'], true) ? $item['route'] : preg_replace('/\.index$/', '', $item['route']).'*'));
@endphp

@if($user)
    <div class="app-shell min-h-screen lg:grid lg:grid-cols-[17rem_minmax(0,1fr)]">
        <aside id="app-sidebar" class="app-shell-chrome app-sidebar hidden border-r border-slate-800 bg-slate-950 text-white lg:sticky lg:top-0 lg:flex lg:h-screen lg:flex-col">
            <div class="border-b border-slate-800/80 px-5 py-5">
                <a href="{{ route('home') }}" class="flex items-center gap-3 rounded-xl focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-blue-400">
                    <span class="grid size-10 place-items-center rounded-xl bg-blue-500 text-lg font-black shadow-lg shadow-blue-950/30">S</span>
                    <span class="min-w-0"><span class="block truncate text-base font-bold tracking-tight">SanCore POS</span><span class="block truncate text-xs text-slate-400">Retail operations</span></span>
                </a>
            </div>

            <nav aria-label="Main navigation" class="app-scroll-hidden min-h-0 flex-1 overflow-y-auto px-3 py-4">
                @foreach($groups as $group)
                    @if(collect($group['items'])->contains('visible', true))
                        <div class="mb-5">
                            <p class="px-3 pb-2 text-[0.6875rem] font-bold uppercase tracking-[0.16em] text-slate-500">{{ $group['label'] }}</p>
                            <div class="space-y-1">
                                @foreach($group['items'] as $item)
                                    @if($item['visible'])
                                        @php($active = request()->routeIs(in_array($item['route'], ['home', 'pos.index'], true) ? $item['route'] : preg_replace('/\.index$/', '', $item['route']).'*'))
                                        <a href="{{ route($item['route']) }}" @class(['app-nav-link', 'app-nav-link-active' => $active]) @if($active) aria-current="page" @endif>
                                            <span class="app-nav-mark">{{ $item['mark'] }}</span><span>{{ $item['label'] }}</span>@if(! empty($item['badge']))<span class="ml-auto rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">{{ $item['badge'] }}<span class="sr-only"> need attention</span></span>@endif
                                        </a>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach

                @if($settingsVisible)
                    <details class="group/settings border-t border-slate-800 pt-4" @if($settingsActive) open @endif>
                        <summary class="flex cursor-pointer list-none items-center justify-between rounded-xl px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-slate-900 hover:text-white">
                            <span class="flex items-center gap-3"><span class="app-nav-mark">ST</span>Settings</span>
                            <svg class="size-4 transition group-open/settings:rotate-180" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m6 8 4 4 4-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </summary>
                        <div class="mt-1 space-y-1 pl-3">
                            @foreach($settingsItems as $item)
                                @if($item['visible'])
                                    @php($active = request()->routeIs($item['route'].'*'))
                                    <a href="{{ route($item['route']) }}" @class(['app-nav-link', 'app-nav-link-active' => $active]) @if($active) aria-current="page" @endif>
                                        <span class="app-nav-mark">{{ $item['mark'] }}</span><span>{{ $item['label'] }}</span>@if(! empty($item['badge']))<span class="ml-auto rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">{{ $item['badge'] }}<span class="sr-only"> need attention</span></span>@endif
                                    </a>
                                @endif
                            @endforeach
                        </div>
                    </details>
                @endif
            </nav>

            <div class="border-t border-slate-800 p-3">
                <div class="flex items-center gap-3 rounded-xl bg-slate-900 px-3 py-3">
                    <span class="grid size-9 shrink-0 place-items-center rounded-full bg-slate-700 text-sm font-black text-white">{{ str($user->name)->substr(0, 1)->upper() }}</span>
                    <span class="min-w-0 flex-1"><span class="block truncate text-sm font-semibold">{{ $user->name }}</span><span class="block truncate text-xs text-slate-400">{{ $user->email }}</span></span>
                </div>
                <form method="post" action="{{ route('logout') }}" class="mt-1">@csrf<button class="w-full rounded-xl px-3 py-2.5 text-left text-sm font-medium text-slate-400 transition hover:bg-slate-900 hover:text-white">Sign out</button></form>
            </div>
        </aside>

        <div class="min-w-0">
            <header class="app-shell-chrome sticky top-0 z-30 border-b border-slate-200/90 bg-white/95 backdrop-blur dark:border-slate-800 dark:bg-slate-950/95">
                <div class="flex min-h-16 items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                    <div class="flex min-w-0 items-center gap-3">
                        <button type="button" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="true" aria-label="Hide sidebar" title="Hide sidebar" class="hidden size-10 shrink-0 place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-sm transition hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-500 lg:grid dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M9 4v16" stroke="currentColor" stroke-width="2"/></svg>
                        </button>
                        <details class="group/mobile relative lg:hidden">
                            <summary class="grid size-10 cursor-pointer list-none place-items-center rounded-xl border border-slate-200 bg-white text-slate-700 shadow-sm dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                                <span class="sr-only">Open navigation</span>
                                <svg class="size-5 group-open/mobile:hidden" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                                <svg class="hidden size-5 group-open/mobile:block" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                            </summary>
                            <div class="fixed inset-x-3 top-16 max-h-[calc(100vh-5rem)] overflow-y-auto rounded-2xl border border-slate-200 bg-white p-3 shadow-2xl dark:border-slate-700 dark:bg-slate-900">
                                @foreach($groups as $group)
                                    @if(collect($group['items'])->contains('visible', true))
                                        <p class="px-3 pb-1 pt-3 text-xs font-bold uppercase tracking-wider text-slate-400">{{ $group['label'] }}</p>
                                        @foreach($group['items'] as $item)
                                            @if($item['visible'])<a href="{{ route($item['route']) }}" class="mobile-nav-link">{{ $item['label'] }}</a>@endif
                                        @endforeach
                                    @endif
                                @endforeach
                                @if($settingsVisible)
                                    <p class="px-3 pb-1 pt-4 text-xs font-bold uppercase tracking-wider text-slate-400">Settings</p>
                                    @foreach($settingsItems as $item)
                                        @if($item['visible'])<a href="{{ route($item['route']) }}" class="mobile-nav-link">{{ $item['label'] }}</a>@endif
                                    @endforeach
                                @endif
                                <div class="mt-3 border-t border-slate-200 px-3 pt-3 dark:border-slate-700">
                                    <label class="app-label">Theme
                                        <select data-theme-select class="app-input">
                                            <option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option>
                                        </select>
                                    </label>
                                </div>
                            </div>
                        </details>
                        <div class="min-w-0"><p class="truncate text-xs font-semibold text-slate-500 dark:text-slate-400">{{ $current['group'] ?? 'Workspace' }}</p><p class="truncate text-sm font-bold text-slate-900 dark:text-white">{{ $current['label'] ?? 'SanCore POS' }}</p></div>
                    </div>
                    <div class="flex items-center gap-2">
                        <label class="relative hidden sm:block">
                            <span class="sr-only">Color theme</span>
                            <select data-theme-select class="min-h-10 rounded-xl border border-slate-200 bg-white py-2 pl-3 pr-9 text-sm font-semibold text-slate-700 shadow-sm dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                                <option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option>
                            </select>
                        </label>
                        @can('pos.view')<a href="{{ route('pos.index') }}" class="hidden rounded-xl bg-slate-950 px-4 py-2 text-sm font-bold text-white transition hover:bg-slate-800 sm:inline-flex">New sale</a>@endcan
                        <span class="grid size-9 place-items-center rounded-full bg-blue-100 text-sm font-black text-blue-800 dark:bg-blue-950 dark:text-blue-200">{{ str($user->name)->substr(0, 1)->upper() }}</span>
                    </div>
                </div>
            </header>

            <main id="main-content" class="min-h-[calc(100vh-4rem)]">
                @if(session('status'))<div role="status" class="app-notice app-notice-success"><strong>Done.</strong><span>{{ session('status') }}</span></div>@endif
                @if(isset($errors) && $errors->any())<div role="alert" class="app-notice app-notice-error"><strong>Please check the form.</strong><ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                @yield('content')
            </main>
        </div>
    </div>
@else
    <label class="fixed right-4 top-4 z-50">
        <span class="sr-only">Color theme</span>
        <select data-theme-select class="min-h-10 rounded-xl border border-slate-200 bg-white py-2 pl-3 pr-9 text-sm font-semibold text-slate-700 shadow-lg dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
            <option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option>
        </select>
    </label>
    <main>
        @if(session('status'))<div role="status" class="app-notice app-notice-success"><span>{{ session('status') }}</span></div>@endif
        @if(isset($errors) && $errors->any())<div role="alert" class="app-notice app-notice-error"><ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @yield('content')
    </main>
@endif
</body>
</html>
