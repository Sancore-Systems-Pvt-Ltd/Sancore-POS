@props(['type', 'id'])
@php
    $service = app(\App\Domain\Administration\Services\AttachmentService::class);
    $viewer = auth()->user();
    $canView = $viewer !== null && $service->canView($viewer, $type, (int) $id);
    $canManage = $viewer !== null && $service->canManage($viewer, $type, (int) $id);
    $files = $canView ? $service->forParent($type, (int) $id) : collect();
    $limits = $service->limits();
    $sizeLabel = fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : number_format(max(1, (int) ceil($bytes / 1024))).' KB';
@endphp
@if($canView)
<section {{ $attributes->class(['app-panel print:hidden']) }} aria-labelledby="attachments-{{ $type }}-{{ $id }}">
    <div class="app-panel-header">
        <div><h2 id="attachments-{{ $type }}-{{ $id }}" class="app-section-title">Attachments</h2><p class="app-help">Supporting files. Removing a file never changes this record or its postings.</p></div>
        <span class="app-badge">{{ $files->whereNull('removed_at')->count() }} {{ str('file')->plural($files->whereNull('removed_at')->count()) }}</span>
    </div>
    <div class="app-table-wrap"><table class="app-table">
        <caption class="sr-only">Attached files</caption>
        <thead><tr><th scope="col">File</th><th scope="col">Added</th><th scope="col">Size</th><th scope="col">Status</th>@if($canManage)<th scope="col"><span class="sr-only">Actions</span></th>@endif</tr></thead>
        <tbody>
        @forelse($files as $file)
            <tr>
                <td>
                    @if($file->removed_at === null)<a class="app-link font-semibold" href="{{ route('attachments.download', $file->id) }}">{{ $file->original_name }}</a>@else<span class="font-semibold line-through">{{ $file->original_name }}</span>@endif
                    @if($file->description)<span class="block text-xs text-[var(--app-muted)]">{{ $file->description }}</span>@endif
                </td>
                <td>{{ $file->created_at }}<span class="block text-xs text-[var(--app-muted)]">{{ $file->uploaded_by_name }}</span></td>
                <td class="tabular-nums">{{ $sizeLabel((int) $file->bytes) }}</td>
                <td>@if($file->removed_at === null)<x-status-badge status="active" label="Available" />@else<x-status-badge status="cancelled" label="Removed" /><span class="block text-xs">{{ $file->removal_reason }} — {{ $file->removed_by_name }}, {{ $file->removed_at }}</span>@endif</td>
                @if($canManage)
                    <td>@if($file->removed_at === null)
                        <form method="POST" action="{{ route('attachments.destroy', $file->id) }}" class="flex flex-wrap items-end gap-2" data-confirm="Remove {{ $file->original_name }}? The record it is attached to will not change.">@csrf @method('DELETE')
                            <label class="app-label">Reason<input name="reason" required maxlength="255" class="app-input"></label>
                            <button class="app-button-ghost">Remove</button>
                        </form>
                    @endif</td>
                @endif
            </tr>
        @empty
            <tr><td colspan="{{ $canManage ? 5 : 4 }}"><div class="app-empty"><p>No files attached.</p></div></td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if($canManage)
        <form method="POST" action="{{ route('attachments.store') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3 border-t border-[var(--app-border)] p-4">@csrf
            <input type="hidden" name="parent_type" value="{{ $type }}"><input type="hidden" name="parent_id" value="{{ $id }}">
            <label class="app-label">File<input type="file" name="file" required class="app-input" accept="{{ collect($limits['types'])->map(fn ($t) => '.'.$t)->implode(',') }}" aria-describedby="attachment-limits-{{ $type }}-{{ $id }}"></label>
            <label class="app-label">Description<input name="description" maxlength="255" class="app-input" placeholder="Optional"></label>
            <button class="app-button-secondary">Attach file</button>
            <p id="attachment-limits-{{ $type }}-{{ $id }}" class="app-help w-full">Allowed: {{ implode(', ', $limits['types']) }}. Up to {{ number_format($limits['max_kb']) }} KB.</p>
        </form>
    @endif
</section>
@endif
