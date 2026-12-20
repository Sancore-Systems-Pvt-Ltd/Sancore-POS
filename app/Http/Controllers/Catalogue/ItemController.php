<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Actions\CatalogueWriter;
use App\Domain\Catalogue\Queries\CatalogueReader;
use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Requests\Catalogue\StoreItemRequest;
use App\Http\Requests\Catalogue\UpdateItemRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ItemController
{
    public function index(Request $request, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        $filters = $request->validate([
            'query' => ['nullable', 'string', 'max:160'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        return response()->json($reader->search(
            $filters,
            $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView),
        ));
    }

    public function show(Request $request, int $item, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        return response()->json(['data' => $reader->item(
            $item,
            $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView),
        )]);
    }

    public function store(StoreItemRequest $request, CatalogueWriter $writer, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        $item = $writer->createItem($request->user(), $request->validated());

        return response()->json(['data' => $reader->item(
            $item,
            $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView),
        )], 201, ['Location' => route('catalogue.items.show', $item)]);
    }

    public function update(UpdateItemRequest $request, int $item, CatalogueWriter $writer, CatalogueReader $reader, AuthorizationService $authorization): JsonResponse
    {
        $writer->updateItem($request->user(), $item, $request->validated());

        return response()->json(['data' => $reader->item(
            $item,
            $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView),
        )]);
    }

    /** The model printed on shelf stickers; editable without resending the whole item. */
    public function updateModel(Request $request, int $item, CatalogueReader $reader, CatalogueAudit $audit, AuthorizationService $authorization): JsonResponse
    {
        $data = $request->validate(['model' => ['nullable', 'string', 'max:120']]);
        abort_unless(DB::table('items')->where('id', $item)->exists(), 404);
        $model = trim((string) ($data['model'] ?? ''));
        DB::table('items')->where('id', $item)->update(['model' => $model === '' ? null : $model, 'updated_at' => now()]);
        $audit->record($request->user()->id, 'item_updated', 'item', $item, ['fields' => ['model']]);

        return response()->json(['data' => $reader->item($item, $authorization->allows($request->user(), PermissionCode::CataloguePurchasePricesView))]);
    }
}
