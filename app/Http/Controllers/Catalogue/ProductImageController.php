<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProductImageController
{
    public function store(Request $request, int $variant, CatalogueAudit $audit): JsonResponse
    {
        $settings = DB::table('catalogue_settings')->find(1);
        $mimeTypes = json_decode($settings->accepted_image_mime_types, true, flags: JSON_THROW_ON_ERROR);
        $data = $request->validate([
            'image' => ['required', 'file', 'max:'.(int) ceil($settings->max_image_bytes / 1024), 'mimetypes:'.implode(',', $mimeTypes)],
            'alt_text' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'between:0,65535'],
        ]);
        $path = $request->file('image')->store("catalogue/{$variant}", 'local');
        if ($path === false) {
            throw new BusinessRuleException('Unable to store the product image.', 'image_store_failed');
        }

        try {
            $id = DB::transaction(function () use ($request, $variant, $audit, $settings, $data, $path): int {
                abort_unless(DB::table('item_variants')->where('id', $variant)->lockForUpdate()->exists(), 404);
                if (DB::table('product_images')->where('item_variant_id', $variant)->count() >= $settings->max_images_per_variant) {
                    throw new BusinessRuleException('This variant has reached its configured image limit.', 'image_limit_reached');
                }
                $file = $request->file('image');
                $id = DB::table('product_images')->insertGetId([
                    'item_variant_id' => $variant,
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'bytes' => $file->getSize(),
                    'alt_text' => $data['alt_text'] ?? null,
                    'sort_order' => $data['sort_order'] ?? 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $audit->record($request->user()->id, 'image_added', 'product_image', $id, ['variant_id' => $variant]);

                return $id;
            }, 3);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['data' => $this->resource($id)], 201);
    }

    public function show(int $image): StreamedResponse
    {
        $record = DB::table('product_images')->find($image);
        abort_if($record === null || ! Storage::disk($record->disk)->exists($record->path), 404);

        return Storage::disk($record->disk)->response($record->path, $record->original_name, [
            'Content-Type' => $record->mime_type,
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroy(Request $request, int $image, CatalogueAudit $audit): JsonResponse
    {
        $record = DB::transaction(function () use ($request, $image, $audit) {
            $record = DB::table('product_images')->where('id', $image)->lockForUpdate()->first();
            abort_if($record === null, 404);
            DB::table('product_images')->where('id', $image)->delete();
            $audit->record($request->user()->id, 'image_removed', 'product_image', $image, ['variant_id' => $record->item_variant_id]);

            return $record;
        }, 3);
        Storage::disk($record->disk)->delete($record->path);

        return response()->json(null, 204);
    }

    private function resource(int $image): array
    {
        $record = DB::table('product_images')->find($image);

        return [
            'id' => (int) $record->id,
            'variant_id' => (int) $record->item_variant_id,
            'url' => route('catalogue.images.show', $record->id),
            'mime_type' => $record->mime_type,
            'bytes' => (int) $record->bytes,
            'alt_text' => $record->alt_text,
            'sort_order' => (int) $record->sort_order,
        ];
    }
}
