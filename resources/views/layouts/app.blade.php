
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <meta name="csrf-token"
          content="{{ csrf_token() }}">

    <title>@yield('title', 'SanCore POS')</title>
    @stack('head')

    @viteReactRefresh
    @vite([
        'resources/css/app.css',
        'resources/js/app.tsx'
    ])
</head>

<body class="min-h-screen bg-slate-100 text-slate-900">
    @php
        $user = auth()->user();
        $navigation = [
            ['label' => 'Overview', 'route' => 'home', 'icon' => '⌂', 'visible' => true],
            ['label' => 'Setup', 'route' => 'organization.show', 'icon' => '⚙', 'visible' => $user?->can('manage-organization')],
            ['label' => 'Counter POS', 'route' => 'pos.index', 'icon' => 'POS', 'visible' => $user?->can('pos.view')],
            ['label' => 'Sales', 'route' => 'sales.index', 'icon' => 'SO', 'visible' => $user?->can('sales.view')],
            ['label' => 'Customer payments', 'route' => 'payments.index', 'icon' => 'PAY', 'visible' => $user?->can('payments.view')],
            ['label' => 'Returns', 'route' => 'returns.index', 'icon' => 'RET', 'visible' => $user?->can('returns.view')],
            ['label' => 'Cash sessions', 'route' => 'sessions.index', 'icon' => 'SES', 'visible' => $user?->can('sessions.view')],
            ['label' => 'Inventory', 'route' => 'inventory.index', 'icon' => 'INV', 'visible' => $user?->can('inventory.view')],
            ['label' => 'Valuation', 'route' => 'valuation.index', 'icon' => 'VAL', 'visible' => $user?->can('valuation.view')],
            ['label' => 'Setup sample sale', 'route' => 'setup-sales.show', 'icon' => 'AT1', 'visible' => $user?->can('sales.setup.view')],
            ['label' => 'Catalogue', 'route' => 'catalogue.index', 'icon' => '▦', 'visible' => $user?->can('catalogue.view')],
            ['label' => 'Purchasing', 'route' => 'purchasing.index', 'icon' => '⇄', 'visible' => $user?->can('purchasing.view')],
            ['label' => 'Supplier billing', 'route' => 'billing.index', 'icon' => '¤', 'visible' => $user?->can('billing.view')],
            ['label' => 'Pricing', 'route' => 'pricing.index', 'icon' => '◈', 'visible' => $user?->can('pricing.view')],
            ['label' => 'Customers & suppliers', 'route' => 'parties.index', 'icon' => '◎', 'visible' => $user?->can('parties.view')],
            ['label' => 'Approvals', 'route' => 'approvals.index', 'icon' => '✓', 'visible' => $user?->can('approvals.request') || $user?->can('approvals.decide')],
            ['label' => 'Team & access', 'route' => 'identity.index', 'icon' => '♙', 'visible' => $user?->can('identity.users.view')],
        ];
    @endphp

    @if($user)
        <div class="min-h-screen lg:flex">
            <aside class="hidden w-72 shrink-0 border-r border-slate-800 bg-slate-950 text-white lg:flex lg:flex-col">
                <div class="border-b border-slate-800 px-6 py-6">
                    <a href="{{ route('home') }}" class="flex items-center gap-3">
                        <span class="grid size-10 place-items-center rounded-xl bg-orange-500 text-lg font-black text-white">S</span>
                        <span><span class="block text-base font-bold tracking-tight">SanCore POS</span><span class="block text-xs text-slate-400">Operations workspace</span></span>
                    </a>
                </div>
                <nav aria-label="Main navigation" class="flex-1 space-y-1 px-4 py-6">
                    <p class="px-3 pb-3 text-[10px] font-bold uppercase tracking-[0.2em] text-slate-500">Workspace</p>
                    @foreach($navigation as $item)
                        @if($item['visible'])
                            <a href="{{ route($item['route']) }}" class="flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-medium transition {{ request()->routeIs($item['route'].'*') ? 'bg-orange-500 text-white shadow-lg shadow-orange-950/30' : 'text-slate-300 hover:bg-slate-800 hover:text-white' }}">
                                <span aria-hidden="true" class="grid size-7 place-items-center rounded-lg bg-white/10 text-base">{{ $item['icon'] }}</span>
                                <span>{{ $item['label'] }}</span>
                            </a>
                        @endif
                    @endforeach
                </nav>
                <div class="border-t border-slate-800 p-4">
                    <div class="mb-3 rounded-xl bg-slate-900 px-3 py-3"><p class="truncate text-sm font-semibold">{{ $user->name }}</p><p class="truncate text-xs text-slate-400">{{ $user->email }}</p></div>
                    <form method="post" action="{{ route('logout') }}">@csrf<button class="w-full rounded-xl px-3 py-2 text-left text-sm text-slate-300 transition hover:bg-slate-800 hover:text-white">Sign out</button></form>
                </div>
            </aside>

            <div class="min-w-0 flex-1">
                <div class="border-b border-slate-200 bg-white px-4 py-3 lg:hidden">
                    <details class="group">
                        <summary class="flex cursor-pointer list-none items-center justify-between rounded-xl bg-slate-950 px-4 py-3 text-white"><span class="font-bold">SanCore POS</span><span class="text-sm text-slate-300 group-open:hidden">Menu</span><span class="hidden text-sm text-slate-300 group-open:inline">Close</span></summary>
                        <nav aria-label="Mobile navigation" class="mt-2 grid gap-1 rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                            @foreach($navigation as $item)
                                @if($item['visible'])<a href="{{ route($item['route']) }}" class="rounded-lg px-3 py-2 text-sm font-medium {{ request()->routeIs($item['route'].'*') ? 'bg-orange-50 text-orange-800' : 'text-slate-700 hover:bg-slate-50' }}">{{ $item['icon'] }} <span class="ml-2">{{ $item['label'] }}</span></a>@endif
                            @endforeach
                            <form method="post" action="{{ route('logout') }}" class="border-t border-slate-100 pt-1">@csrf<button class="w-full rounded-lg px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">Sign out</button></form>
                        </nav>
                    </details>
                </div>
                <main>
    @else
        <main>
    @endif
        @if (session('status'))
            <p role="status" class="mx-auto max-w-5xl px-8 pt-4 text-green-800">{{ session('status') }}</p>
        @endif
        @if (isset($errors) && $errors->any())
            <ul role="alert" class="mx-auto max-w-5xl px-8 pt-4 text-red-800">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @yield('content')
                </main>
            @if($user)
            </div>
        </div>
        @endif

</body>
</html>
