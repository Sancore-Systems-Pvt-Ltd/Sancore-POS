@extends('layouts.app')

@section('title', 'Data import & export | SanCore POS')

@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div>
            <p class="app-eyebrow">Administration</p>
            <h1 class="app-page-title">Data import, exports & recovery</h1>
            <p class="app-page-description">Validate and commit CSV opening/master batches, download portable records, and review recovery verification history.</p>
        </div>
    </header>

    @if ($canManage)
        <section class="app-panel p-5 space-y-4">
            <div>
                <h2 class="app-section-title">1. Download CSV templates</h2>
                <p class="app-help">Use documented headers and integer minor currency units (e.g. LKR 1,500.00 = 150000).</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a class="app-button-secondary" href="{{ route('data.import.opening-dues.template', ['party' => 'items']) }}">Items template</a>
                <a class="app-button-secondary" href="{{ route('data.import.opening-dues.template', ['party' => 'parties']) }}">Parties template</a>
                <a class="app-button-secondary" href="{{ route('data.import.opening-dues.template', ['party' => 'stock']) }}">Opening stock template</a>
                <a class="app-button-secondary" href="{{ route('data.import.opening-dues.template', ['party' => 'customer']) }}">Customer opening dues</a>
                <a class="app-button-secondary" href="{{ route('data.import.opening-dues.template', ['party' => 'supplier']) }}">Supplier opening dues</a>
            </div>
        </section>

        <section class="app-panel p-5 space-y-4">
            <div>
                <h2 class="app-section-title">2. Upload, preview & commit CSV batch</h2>
                <p class="app-help">Preview validates every row and reconciliation total before anything is posted. Identical committed files cannot be replayed.</p>
            </div>
            <form id="data-import-form" class="grid gap-4 sm:grid-cols-3 sm:items-end" enctype="multipart/form-data">
                <label class="app-label">
                    Import target
                    <select id="import-target" class="app-input" required>
                        <option value="items">Items master</option>
                        <option value="customer-parties">Customers master</option>
                        <option value="supplier-parties">Suppliers master</option>
                        <option value="opening-stock">Opening stock</option>
                        <option value="customer-dues">Customer opening dues</option>
                        <option value="supplier-dues">Supplier opening dues</option>
                    </select>
                </label>
                <label class="app-label">
                    CSV file
                    <input id="import-file" class="app-input" type="file" accept=".csv,.txt" required>
                </label>
                <div class="flex flex-wrap gap-2">
                    <button id="preview-btn" class="app-button-secondary" type="button">Preview batch</button>
                    <button id="commit-btn" class="app-button-primary" type="button" disabled>Commit batch</button>
                </div>
            </form>
            <div id="import-feedback" class="hidden rounded-xl border p-4 text-sm"></div>
            <div id="import-preview" class="hidden space-y-3">
                <div id="import-summary" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5"></div>
                <div class="app-table-wrap">
                    <table class="app-table">
                        <thead><tr><th>Row</th><th>Status</th><th>Reason</th><th>Values</th></tr></thead>
                        <tbody id="import-preview-rows"></tbody>
                    </table>
                </div>
            </div>
        </section>
    @endif

    @if ($canExport)
        <section class="app-panel p-5 space-y-4">
            <div>
                <h2 class="app-section-title">3. Portable CSV exports</h2>
                <p class="app-help">All protected data exports are audited under your account.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a class="app-button-secondary" href="{{ route('data.export.parties', ['party' => 'customer']) }}">Customer records CSV</a>
                <a class="app-button-secondary" href="{{ route('data.export.parties', ['party' => 'supplier']) }}">Supplier records CSV</a>
                @foreach ($datasets as $slug => $label)
                    <a class="app-button-secondary" href="{{ route('data.export.dataset', ['dataset' => $slug]) }}">{{ $label }}</a>
                    <a class="app-button-secondary" href="{{ route('data.export.dataset', ['dataset' => $slug, 'async' => 1]) }}">{{ $label }} in background</a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($canManage)
        <div class="grid gap-6 xl:grid-cols-2">
            <section class="app-panel">
                <div class="app-panel-header">
                    <div><h2 class="app-section-title">Recent import batches</h2></div>
                    <span class="app-badge">{{ $batches->count() }}</span>
                </div>
                <div class="app-table-wrap">
                    <table class="app-table">
                        <thead><tr><th>ID</th><th>Kind</th><th>Rows</th><th>By</th><th>Created</th></tr></thead>
                        <tbody>
                            @forelse ($batches as $batch)
                                <tr>
                                    <td>#{{ $batch->id }}</td>
                                    <td>{{ str($batch->kind)->replace('_', ' ')->headline() }}</td>
                                    <td>{{ $batch->row_count }}</td>
                                    <td>{{ $batch->actor_name ?: 'System' }}</td>
                                    <td>{{ $batch->created_at }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="app-empty">No import batches committed yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="app-panel">
                <div class="app-panel-header">
                    <div><h2 class="app-section-title">Recovery verifications</h2></div>
                    <span class="app-badge">{{ $verifications->count() }}</span>
                </div>
                <div class="app-table-wrap">
                    <table class="app-table">
                        <thead><tr><th>ID</th><th>Status</th><th>Tables</th><th>Files</th><th>Verified at</th></tr></thead>
                        <tbody>
                            @forelse ($verifications as $v)
                                <tr>
                                    <td>#{{ $v->id }}</td>
                                    <td><x-status-badge :status="$v->status" /></td>
                                    <td>{{ $v->table_count }}</td>
                                    <td>{{ $v->private_file_count }}</td>
                                    <td>{{ $v->verified_at }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="app-empty">No recovery verifications recorded yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    @endif
</div>

@if ($canManage)
<script>
(() => {
    const routes = {
        'items': { url: @json(route('data.import.items')), extra: {} },
        'customer-parties': { url: @json(route('data.import.parties')), extra: { party: 'customer' } },
        'supplier-parties': { url: @json(route('data.import.parties')), extra: { party: 'supplier' } },
        'opening-stock': { url: @json(route('data.import.opening-stock')), extra: {} },
        'customer-dues': { url: @json(route('data.import.opening-dues')), extra: { party: 'customer' } },
        'supplier-dues': { url: @json(route('data.import.opening-dues')), extra: { party: 'supplier' } },
    };
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const targetEl = document.getElementById('import-target');
    const fileEl = document.getElementById('import-file');
    const previewBtn = document.getElementById('preview-btn');
    const commitBtn = document.getElementById('commit-btn');
    const feedbackEl = document.getElementById('import-feedback');
    const previewEl = document.getElementById('import-preview');
    const summaryEl = document.getElementById('import-summary');
    const rowsEl = document.getElementById('import-preview-rows');

    const submitImport = async (commit) => {
        const file = fileEl.files?.[0];
        if (!file) {
            feedbackEl.className = 'rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950';
            feedbackEl.textContent = 'Select a CSV file first.';
            return;
        }
        const cfg = routes[targetEl.value];
        const body = new FormData();
        body.append('file', file);
        if (commit) body.append('commit', '1');
        Object.entries(cfg.extra).forEach(([k, v]) => body.append(k, v));

        const res = await fetch(cfg.url, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
            body,
        });
        const data = await res.json();
        if (!res.ok) {
            commitBtn.disabled = true;
            feedbackEl.className = 'rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900';
            feedbackEl.textContent = data.message || 'Import validation failed.';
            return;
        }
        const s = data.summary || {};
        feedbackEl.className = data.committed
            ? 'rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-950'
            : 'rounded-xl border border-blue-300 bg-blue-50 p-4 text-sm text-blue-950';
        feedbackEl.textContent = data.committed
            ? 'Batch committed successfully (' + (s.creates ?? data.rows.length) + ' rows posted).'
            : (data.already_committed ? 'This exact file was already committed and cannot be replayed.' : 'Preview complete. Review row statuses and reconciliation totals below.');

        commitBtn.disabled = Boolean(data.committed || data.already_committed || (s.rejected ?? 0) > 0 || (s.duplicates ?? 0) > 0);
        previewEl.classList.remove('hidden');
        summaryEl.innerHTML = [
            ['Creates', s.creates ?? 0],
            ['Updates', s.updates ?? 0],
            ['Duplicates', s.duplicates ?? 0],
            ['Rejected', s.rejected ?? 0],
            ['Reconciliation', JSON.stringify(s.reconciliation ?? {})],
        ].map(([label, val]) => `<div class="metric-card"><p class="metric-label">${label}</p><p class="mt-1 text-sm font-bold">${val}</p></div>`).join('');

        rowsEl.innerHTML = (data.rows || []).map((r) => `<tr><td>${r.row}</td><td>${r.status || (r.valid ? 'create' : 'rejected')}</td><td>${r.reason || '—'}</td><td class="font-mono text-xs">${JSON.stringify(r.values)}</td></tr>`).join('');
    };

    previewBtn?.addEventListener('click', () => submitImport(false));
    commitBtn?.addEventListener('click', () => submitImport(true));
})();
</script>
@endif
@endsection
