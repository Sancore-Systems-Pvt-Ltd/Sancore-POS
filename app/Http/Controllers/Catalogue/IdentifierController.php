<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Actions\CatalogueWriter;
use App\Http\Requests\Catalogue\IdentifierRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class IdentifierController
{
    public function store(IdentifierRequest $request, int $variant, CatalogueWriter $writer): JsonResponse
    {
        $id = $writer->saveIdentifier($request->user(), $variant, $request->validated());

        return response()->json(['data' => DB::table('item_identifiers')->find($id)], 201);
    }

    public function update(IdentifierRequest $request, int $identifier, CatalogueWriter $writer): JsonResponse
    {
        $variant = DB::table('item_identifiers')->where('id', $identifier)->value('item_variant_id');
        abort_if($variant === null, 404);
        $writer->saveIdentifier($request->user(), (int) $variant, $request->validated(), $identifier);

        return response()->json(['data' => DB::table('item_identifiers')->find($identifier)]);
    }
}
