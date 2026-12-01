<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Actions\CategoryWriter;
use App\Domain\Catalogue\Queries\CatalogueReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CategoryController
{
    public function index(CatalogueReader $reader): JsonResponse
    {
        $data = DB::table('categories')->orderBy('name')->get()->map(fn ($category): array => [
            'id' => (int) $category->id,
            'parent_id' => $category->parent_id ? (int) $category->parent_id : null,
            'name' => $category->name,
            'description' => $category->description,
            'path' => $reader->categoryPath((int) $category->id),
            'active' => (bool) $category->active,
        ]);

        return response()->json(['data' => $data]);
    }

    public function store(Request $request, CategoryWriter $writer): JsonResponse
    {
        $id = $writer->save($request->user(), $this->validated($request));

        return response()->json(['data' => DB::table('categories')->find($id)], 201);
    }

    public function update(Request $request, int $category, CategoryWriter $writer): JsonResponse
    {
        $writer->save($request->user(), $this->validated($request), $category);

        return response()->json(['data' => DB::table('categories')->find($category)]);
    }

    public function status(Request $request, int $category, CategoryWriter $writer): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']]);
        $writer->status($request->user(), $category, $request->boolean('active'), $data['reason']);

        return response()->json(['data' => DB::table('categories')->find($category)]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'parent_id' => ['nullable', 'integer', 'exists:categories,id'],
            'active' => ['required', 'boolean'],
        ]);
    }
}
