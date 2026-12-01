<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class CategoryWriter
{
    public function __construct(private readonly CatalogueAudit $audit) {}

    public function save(User $actor, array $data, ?int $categoryId = null): int
    {
        try {
            return DB::transaction(function () use ($actor, $data, $categoryId): int {
                $parents = DB::table('categories')->lockForUpdate()->pluck('parent_id', 'id');
                if ($categoryId !== null) {
                    abort_unless($parents->has($categoryId), 404);
                }
                $parentId = $data['parent_id'] ?? null;
                $cursor = $parentId;
                $seen = [];
                while ($cursor !== null) {
                    if ($cursor === $categoryId || isset($seen[$cursor])) {
                        throw new BusinessRuleException('A category cannot be its own ancestor.', 'category_cycle');
                    }
                    if (! $parents->has($cursor)) {
                        throw new BusinessRuleException('Choose an existing parent category.', 'invalid_category_parent');
                    }
                    $seen[$cursor] = true;
                    $cursor = $parents[$cursor];
                }
                if ($parentId !== null && ! DB::table('categories')->where('id', $parentId)->where('active', true)->exists()) {
                    throw new BusinessRuleException('Choose an active parent category.', 'inactive_reference');
                }
                $normalized = mb_strtolower(trim($data['name']), 'UTF-8');
                $values = [
                    'parent_id' => $parentId,
                    'name' => trim($data['name']),
                    'normalized_name' => $normalized,
                    'root_name_key' => $parentId === null ? $normalized : null,
                    'description' => $data['description'] ?? null,
                    'active' => $data['active'],
                    'updated_at' => now(),
                ];
                if ($categoryId === null) {
                    $categoryId = DB::table('categories')->insertGetId($values + ['created_at' => now()]);
                    $action = 'category_created';
                } else {
                    DB::table('categories')->where('id', $categoryId)->update($values);
                    $action = 'category_updated';
                }
                $this->audit->record($actor->id, $action, 'category', $categoryId, ['parent_id' => $parentId]);

                return $categoryId;
            }, 3);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23000') {
                throw new BusinessRuleException('A category with this name already exists under the selected parent.', 'category_name_conflict');
            }
            throw $exception;
        }
    }

    public function status(User $actor, int $categoryId, bool $active, string $reason): void
    {
        DB::transaction(function () use ($actor, $categoryId, $active, $reason): void {
            $category = DB::table('categories')->where('id', $categoryId)->lockForUpdate()->first();
            abort_if($category === null, 404);
            if (! $active && (DB::table('items')->where('category_id', $categoryId)->where('active', true)->exists()
                || DB::table('categories')->where('parent_id', $categoryId)->where('active', true)->exists())) {
                throw new BusinessRuleException('Deactivate active child categories and items first.', 'reference_in_use');
            }
            DB::table('categories')->where('id', $categoryId)->update(['active' => $active, 'updated_at' => now()]);
            $this->audit->record($actor->id, $active ? 'category_activated' : 'category_deactivated', 'category', $categoryId, ['reason' => $reason]);
        }, 3);
    }
}
