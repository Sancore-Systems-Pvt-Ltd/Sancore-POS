@extends('layouts.app')

@section('title', 'Identity administration | SanCore POS')

@section('content')
<div class="app-page max-w-6xl space-y-6">
    <header class="app-page-header">
        <div><p class="app-eyebrow">Settings</p><h1 class="app-page-title">Team & access</h1><p class="app-page-description">Manage staff accounts, assigned roles and active sign-in sessions.</p></div>
        <a href="{{ route('organization.show') }}#staff-assignments" class="app-button-secondary">Location assignments</a>
    </header>

    @if ($canCreate)
        <section class="app-panel p-6">
            <p class="app-eyebrow">New team member</p><h2 class="app-section-title">Create staff account</h2>
            <form method="POST" action="{{ route('identity.users.store') }}" class="mt-4 grid gap-4 md:grid-cols-3">
                @csrf
                <input name="name" placeholder="Full name" aria-label="Full name" required class="app-input mt-0">
                <input type="email" name="email" placeholder="Email address" aria-label="Email address" required class="app-input mt-0">
                <button class="app-button-primary">Create account</button>
            </form>
        </section>
    @endif

    <section class="app-panel p-6">
        <p class="app-eyebrow">Directory</p><h2 class="app-section-title">Staff accounts</h2>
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
        <section class="app-panel p-6">
            <p class="app-eyebrow">Security</p><h2 class="app-section-title">Active sessions</h2>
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
        <section class="app-panel p-6">
            <p class="app-eyebrow">Audit</p><h2 class="app-section-title">Identity activity</h2>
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
