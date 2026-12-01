<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Actions\CatalogueWriter;
use App\Domain\Catalogue\Queries\CatalogueReader;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Requests\Catalogue\AddVariantsRequest;
use App\Http\Requests\Catalogue\VariantRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class VariantController
{
    public function store(AddVariantsRequest $request, int $item, CatalogueWriter $writer, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        $ids = $writer->addVariants($request->user(), $item, $request->validated('variants'));
        $detail = $reader->item($item, $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView));

        return response()->json(['data' => collect($detail['variants'])->whereIn('id', $ids)->values()], 201);
    }

    public function update(VariantRequest $request, int $variant, CatalogueWriter $writer, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        $writer->updateVariant($request->user(), $variant, $request->validated());
        $item = (int) DB::table('item_variants')->where('id', $variant)->value('item_id');
        $detail = $reader->item($item, $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView));

        return response()->json(['data' => collect($detail['variants'])->firstWhere('id', $variant)]);
    }
}
