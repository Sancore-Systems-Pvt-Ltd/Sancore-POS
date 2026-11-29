@extends('layouts.app')

@section('title', 'Exception approvals | SanCore POS')

@section('content')
<div class="mx-auto max-w-5xl space-y-8 px-6 py-10">
    <header class="flex items-center justify-between">
        <h1 class="text-3xl font-semibold">Exception approvals</h1>
        <a href="{{ url('/') }}" class="underline">Home</a>
    </header>

    @if ($canRequest)
        <section class="rounded-xl border bg-white p-6">
            <h2 class="text-xl font-semibold">Request approval</h2>
            <form method="POST" action="{{ route('approvals.store') }}" class="mt-4 grid gap-4 md:grid-cols-2">
                @csrf
                <label>Protected action
                    <select name="permission" required class="mt-1 block w-full rounded border p-2">
                        @foreach ($permissions as $permission)<option value="{{ $permission->code }}">{{ $permission->name }}</option>@endforeach
                    </select>
                </label>
                <label>Register (when applicable)
                    <select name="register_id" class="mt-1 block w-full rounded border p-2">
                        <option value="">No register</option>
                        @foreach ($registers as $register)<option value="{{ $register->id }}">{{ $register->name }}</option>@endforeach
                    </select>
                </label>
                <label>Exact amount in minor units
                    <input type="number" name="amount_minor" min="0" class="mt-1 block w-full rounded border p-2">
                </label>
                <label>Business reason
                    <textarea name="reason" required maxlength="1000" class="mt-1 block w-full rounded border p-2"></textarea>
                </label>
                <button class="rounded bg-gray-900 px-4 py-2 text-white md:col-span-2">Request approval</button>
            </form>
        </section>
    @endif

    <section class="rounded-xl border bg-white p-6">
        <h2 class="text-xl font-semibold">Requests</h2>
        <div class="mt-4 space-y-4">
            @forelse ($approvals as $approval)
                <article class="rounded border p-4">
                    <p><strong>{{ $approval->permission->name }}</strong> — {{ $approval->status }}</p>
                    <p>Requester: {{ $approval->requester->name }} | Amount: {{ $approval->amount_minor ?? 'not specified' }}</p>
                    <p>Reason: {{ $approval->reason }}</p>
                    @if ($canDecide && $approval->status === 'pending')
                        <form method="POST" action="{{ route('approvals.decide', $approval) }}" class="mt-3 flex gap-3">
                            @csrf @method('PATCH')
                            <button name="decision" value="approved" class="underline">Approve for 30 minutes</button>
                            <button name="decision" value="rejected" class="underline">Reject</button>
                        </form>
                    @endif
                </article>
            @empty
                <p>No approval requests.</p>
            @endforelse
        </div>
    </section>
</div>
@endsection
