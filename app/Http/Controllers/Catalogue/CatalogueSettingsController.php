<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Services\CatalogueAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CatalogueSettingsController
{
    public function show(): JsonResponse
    {
        $settings = DB::table('catalogue_settings')->find(1);
        $settings->accepted_image_mime_types = json_decode($settings->accepted_image_mime_types, true, flags: JSON_THROW_ON_ERROR);

        return response()->json(['data' => $settings]);
    }

    public function update(Request $request, CatalogueAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'max_images_per_variant' => ['required', 'integer', 'between:1,50'],
            'max_image_bytes' => ['required', 'integer', 'between:1024,52428800'],
            'accepted_image_mime_types' => ['required', 'array', 'between:1,10'],
            'accepted_image_mime_types.*' => ['required', 'in:image/jpeg,image/png,image/webp'],
        ]);
        DB::transaction(function () use ($request, $audit, $data): void {
            DB::table('catalogue_settings')->where('id', 1)->lockForUpdate()->update([
                'max_images_per_variant' => $data['max_images_per_variant'],
                'max_image_bytes' => $data['max_image_bytes'],
                'accepted_image_mime_types' => json_encode(array_values(array_unique($data['accepted_image_mime_types'])), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            $audit->record($request->user()->id, 'catalogue_settings_updated', 'catalogue_settings', 1, [
                'fields' => array_keys($data),
            ]);
        }, 3);

        return $this->show();
    }
}
