@extends('layouts.app')
@section('title', 'Failed job | SanCore POS')
@section('content')
<div class="app-page space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow"><a class="app-link" href="{{ route('notifications.index') }}">Notifications</a></p><h1 class="app-page-title">{{ $name }}</h1><p class="app-page-description">Failed on queue {{ $job->queue }} at {{ $job->failed_at }}. Retry it from the server with <code>php artisan queue:retry {{ $job->uuid }}</code> after fixing the cause.</p></div>
    </header>
    <section class="app-panel p-5">
        <dl class="grid gap-4 sm:grid-cols-3">
            <div><dt class="app-label">Job ID</dt><dd class="font-mono text-xs">{{ $job->uuid }}</dd></div>
            <div><dt class="app-label">Connection</dt><dd>{{ $job->connection }}</dd></div>
            <div><dt class="app-label">Attempts</dt><dd>{{ $attempts ?? '—' }}</dd></div>
        </dl>
    </section>
    <section class="app-panel">
        <div class="app-panel-header"><h2 class="app-section-title">Error</h2></div>
        <pre class="max-h-[32rem] overflow-auto p-4 font-mono text-xs">{{ \Illuminate\Support\Str::limit($job->exception, 8000) }}</pre>
    </section>
</div>
@endsection
