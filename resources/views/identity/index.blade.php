@extends('layouts.app')

@section('title', 'Identity administration | SanCore POS')

@section('content')
<div class="mx-auto max-w-6xl space-y-8 px-6 py-10">
    <header class="flex items-center justify-between">
        <h1 class="text-3xl font-semibold">Identity administration</h1>
        <a href="{{ route('organization.show') }}" class="underline">Back to setup</a>
    </header>

    @if ($canCreate)
        <section class="rounded-xl border bg-white p-6">
            <h2 class="text-xl font-semibold">Create staff account</h2>
            <form method="POST" action="{{ route('identity.users.store') }}" class="mt-4 grid gap-4 md:grid-cols-3">
                @csrf
                <input name="name" placeholder="Full name" required class="rounded-md border px-3 py-2">
                <input type="email" name="email" placeholder="Email" required class="rounded-md border px-3 py-2">
                <button class="rounded-md bg-gray-900 px-4 py-2 text-white">Create account</button>
            </form>
        </section>
    @endif

    <section class="rounded-xl border bg-white p-6">
        <h2 class="text-xl font-semibold">Staff accounts</h2>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full border-collapse text-left">
                <thead><tr><th class="p-2">Staff</th><th class="p-2">Status</th><th class="p-2">Roles</th><th class="p-2">Actions</th></tr></thead>
                <tbody>
                @foreach ($users as $staffUser)
                    <tr class="border-t align-top">
                        <td class="p-2">{{ $staffUser->name }}<br><span class="text-sm text-gray-600">{{ $staffUser->email }}</span></td>
                        <td class="p-2">{{ $staffUser->active ? 'Active' : 'Inactive' }}</td>
                        <td class="p-2">{{ $staffUser->roles->pluck('name')->join(', ') ?: 'No role' }}</td>
                        <td class="space-y-2 p-2">
                            @if ($canEditStatus)
                                <form method="POST" action="{{ route('identity.users.status', $staffUser) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="active" value="{{ $staffUser->active ? 0 : 1 }}">
                                    <button class="underline">{{ $staffUser->active ? 'Deactivate' : 'Activate' }}</button>
                                </form>
                            @endif
                            @if ($canAssignRoles)
                                <form method="POST" action="{{ route('identity.roles.update') }}" class="flex flex-wrap gap-2">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $staffUser->id }}">
                                    <select name="role" class="rounded border px-2 py-1">
                                        @foreach ($roles as $role)
                                            <option value="{{ $role->code }}">{{ $role->name }}</option>
                                        @endforeach
                                    </select>
                                    <select name="enabled" class="rounded border px-2 py-1">
                                        <option value="1">Assign</option><option value="0">Revoke</option>
                                    </select>
                                    <button class="underline">Save role</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($canRevokeSessions)
        <section class="rounded-xl border bg-white p-6">
            <h2 class="text-xl font-semibold">Active sessions</h2>
            <ul class="mt-4 divide-y">
                @forelse ($sessions as $session)
                    <li class="flex items-center justify-between py-3">
                        <span>{{ $session->user->name }} — last active {{ $session->last_activity_at }}</span>
                        <form method="POST" action="{{ route('identity.sessions.revoke', $session->id) }}">
                            @csrf @method('DELETE')
                            <button class="underline">Revoke</button>
                        </form>
                    </li>
                @empty
                    <li>No active tracked sessions.</li>
                @endforelse
            </ul>
        </section>
    @endif

    @if ($canViewAudit)
        <section class="rounded-xl border bg-white p-6">
            <h2 class="text-xl font-semibold">Identity audit</h2>
            <ul class="mt-4 divide-y">
                @forelse ($auditEvents as $event)
                    <li class="py-2">{{ $event->created_at }} — {{ $event->action }} — user {{ $event->subject_user_id ?? 'n/a' }}</li>
                @empty
                    <li>No identity events recorded.</li>
                @endforelse
            </ul>
        </section>
    @endif
</div>
@endsection
