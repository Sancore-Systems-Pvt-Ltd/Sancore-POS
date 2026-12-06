<nav class="flex flex-wrap gap-2" aria-label="Valuation sections">
    <a href="{{ route('valuation.index') }}" class="{{ request()->routeIs('valuation.index', 'valuation.items.*', 'valuation.layers.*') ? 'app-button-primary' : 'app-button-secondary' }}" @if(request()->routeIs('valuation.index')) aria-current="page" @endif>As-of valuation</a>
    <a href="{{ route('valuation.reconciliation') }}" class="{{ request()->routeIs('valuation.reconciliation') ? 'app-button-primary' : 'app-button-secondary' }}" @if(request()->routeIs('valuation.reconciliation')) aria-current="page" @endif>Period reconciliation</a>
    <a href="{{ route('valuation.provisional') }}" class="{{ request()->routeIs('valuation.provisional') ? 'app-button-primary' : 'app-button-secondary' }}" @if(request()->routeIs('valuation.provisional')) aria-current="page" @endif>Provisional costs</a>
    @can('valuation.periods.manage')<a href="{{ route('valuation.periods.index') }}" class="{{ request()->routeIs('valuation.periods.*') ? 'app-button-primary' : 'app-button-secondary' }}" @if(request()->routeIs('valuation.periods.*')) aria-current="page" @endif>Reporting periods</a>@endcan
</nav>
