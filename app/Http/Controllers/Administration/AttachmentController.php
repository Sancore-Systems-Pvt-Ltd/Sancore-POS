<?php

namespace App\Http\Controllers\Administration;

use App\Domain\Administration\Services\AttachmentService;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Shared attachments for parties and transactions (FR-ADM-02, FR-ADM-07, NFR-13). */
final class AttachmentController extends Controller
{
    use HandlesOperations;

    public function store(Request $request, AttachmentService $attachments): JsonResponse|RedirectResponse
    {
        $limits = $attachments->limits();
        $data = $request->validate([
            'parent_type' => ['required', 'string', Rule::in(array_keys(AttachmentService::PARENTS))],
            'parent_id' => ['required', 'integer', 'min:1'],
            'file' => ['required', 'file', 'max:'.$limits['max_kb']],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->operate($request,
            fn (): int => $attachments->store($request->user(), $data['parent_type'], (int) $data['parent_id'], $data['file'], $data['description'] ?? null),
            'Attachment added.', fn (int $id): array => ['attachment_id' => $id], null, 201);
    }

    public function download(Request $request, int $attachment, AttachmentService $attachments): StreamedResponse
    {
        $record = $attachments->find($attachment);
        abort_unless($attachments->canView($request->user(), $record->parent_type, (int) $record->parent_id), 403);
        abort_if($record->removed_at !== null || ! $attachments->exists($record), 404);

        // Always a download, never rendered inline, so an uploaded file cannot run in the application's origin.
        return Storage::disk($record->disk)->download($record->path, $record->original_name, [
            'Content-Type' => $record->mime_type, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, int $attachment, AttachmentService $attachments): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->operate($request, fn () => $attachments->remove($request->user(), $attachment, $data['reason']),
            'Attachment removed. The record it belonged to is unchanged.', fn (): array => ['attachment_id' => $attachment, 'removed' => true]);
    }
}
