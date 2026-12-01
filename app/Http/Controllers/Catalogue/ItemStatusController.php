<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Actions\CatalogueWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ItemStatusController
{
    public function update(Request $request, int $item, CatalogueWriter $writer): JsonResponse
    {
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $writer->setItemStatus($request->user(), $item, $request->boolean('active'), $data['reason']);
        $saved = DB::table('items')->find($item, ['id', 'active', 'deactivated_at', 'deactivated_by']);

        return response()->json(['data' => $saved]);
    }
}
