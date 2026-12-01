<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReferenceDataController
{
    public function brands(): JsonResponse
    {
        return response()->json(['data' => DB::table('brands')->orderBy('name')->get()]);
    }

    public function storeBrand(Request $request, CatalogueAudit $audit): JsonResponse
    {
        $id = $this->saveBrand($request, $audit);

        return response()->json(['data' => DB::table('brands')->find($id)], 201);
    }

    public function updateBrand(Request $request, int $brand, CatalogueAudit $audit): JsonResponse
    {
        $this->saveBrand($request, $audit, $brand);

        return response()->json(['data' => DB::table('brands')->find($brand)]);
    }

    public function brandStatus(Request $request, int $brand, CatalogueAudit $audit): JsonResponse
    {
        $this->setStatus($request, $audit, 'brands', 'brand', $brand, 'brand_id');

        return response()->json(['data' => DB::table('brands')->find($brand)]);
    }

    public function units(): JsonResponse
    {
        return response()->json(['data' => DB::table('units')->orderBy('code')->get()]);
    }

    public function suppliers(): JsonResponse
    {
        return response()->json(['data' => DB::table('suppliers')->orderBy('name')->get()]);
    }

    public function storeSupplier(Request $request, CatalogueAudit $audit): JsonResponse
    {
        $id = $this->saveSupplier($request, $audit);

        return response()->json(['data' => DB::table('suppliers')->find($id)], 201);
    }

    public function updateSupplier(Request $request, int $supplier, CatalogueAudit $audit): JsonResponse
    {
        $this->saveSupplier($request, $audit, $supplier);

        return response()->json(['data' => DB::table('suppliers')->find($supplier)]);
    }

    public function supplierStatus(Request $request, int $supplier, CatalogueAudit $audit): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $audit, $data, $supplier): void {
            abort_unless(DB::table('suppliers')->where('id', $supplier)->lockForUpdate()->exists(), 404);
            if (! $request->boolean('active') && (DB::table('items')->where('preferred_supplier_id', $supplier)->where('active', true)->exists()
                || DB::table('item_variants')->where('preferred_supplier_id', $supplier)->where('active', true)->exists())) {
                throw new BusinessRuleException('Remove this preferred supplier from active items first.', 'reference_in_use');
            }
            DB::table('suppliers')->where('id', $supplier)->update(['active' => $request->boolean('active'), 'updated_at' => now()]);
            $audit->record($request->user()->id, $request->boolean('active') ? 'supplier_activated' : 'supplier_deactivated', 'supplier', $supplier, ['reason' => $data['reason']]);
        }, 3);

        return response()->json(['data' => DB::table('suppliers')->find($supplier)]);
    }

    public function storeUnit(Request $request, CatalogueAudit $audit): JsonResponse
    {
        $id = $this->saveUnit($request, $audit);

        return response()->json(['data' => DB::table('units')->find($id)], 201);
    }

    public function updateUnit(Request $request, int $unit, CatalogueAudit $audit): JsonResponse
    {
        $this->saveUnit($request, $audit, $unit);

        return response()->json(['data' => DB::table('units')->find($unit)]);
    }

    public function unitStatus(Request $request, int $unit, CatalogueAudit $audit): JsonResponse
    {
        $this->setStatus($request, $audit, 'units', 'unit', $unit, 'unit_id');

        return response()->json(['data' => DB::table('units')->find($unit)]);
    }

    private function saveBrand(Request $request, CatalogueAudit $audit, ?int $id = null): int
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'active' => ['required', 'boolean']]);

        return DB::transaction(function () use ($request, $audit, $data, $id): int {
            if ($id !== null) {
                abort_unless(DB::table('brands')->where('id', $id)->lockForUpdate()->exists(), 404);
            }
            $values = [
                'name' => trim($data['name']),
                'normalized_name' => mb_strtolower(trim($data['name']), 'UTF-8'),
                'active' => $data['active'],
                'updated_at' => now(),
            ];
            try {
                if ($id === null) {
                    $id = DB::table('brands')->insertGetId($values + ['created_at' => now()]);
                } else {
                    DB::table('brands')->where('id', $id)->update($values);
                }
            } catch (QueryException $exception) {
                if (($exception->errorInfo[0] ?? null) === '23000') {
                    throw new BusinessRuleException('This brand name is already in use.', 'reference_name_conflict');
                }
                throw $exception;
            }
            $audit->record($request->user()->id, 'brand_saved', 'brand', $id);

            return $id;
        }, 3);
    }

    private function saveUnit(Request $request, CatalogueAudit $audit, ?int $id = null): int
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/\A[A-Z0-9._-]{1,24}\z/'],
            'name' => ['required', 'string', 'max:80'],
            'allows_fractional' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
        ]);

        return DB::transaction(function () use ($request, $audit, $data, $id): int {
            if ($id !== null) {
                abort_unless(DB::table('units')->where('id', $id)->lockForUpdate()->exists(), 404);
            }
            try {
                if ($id === null) {
                    $id = DB::table('units')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
                } else {
                    DB::table('units')->where('id', $id)->update($data + ['updated_at' => now()]);
                }
            } catch (QueryException $exception) {
                if (($exception->errorInfo[0] ?? null) === '23000') {
                    throw new BusinessRuleException('This unit code is already in use.', 'reference_name_conflict');
                }
                throw $exception;
            }
            $audit->record($request->user()->id, 'unit_saved', 'unit', $id);

            return $id;
        }, 3);
    }

    private function saveSupplier(Request $request, CatalogueAudit $audit, ?int $id = null): int
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/\A[A-Z0-9._-]{1,32}\z/'],
            'name' => ['required', 'string', 'max:160'],
            'active' => ['required', 'boolean'],
        ]);

        return DB::transaction(function () use ($request, $audit, $data, $id): int {
            if ($id !== null) {
                abort_unless(DB::table('suppliers')->where('id', $id)->lockForUpdate()->exists(), 404);
            }
            try {
                if ($id === null) {
                    $id = DB::table('suppliers')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
                } else {
                    DB::table('suppliers')->where('id', $id)->update($data + ['updated_at' => now()]);
                }
            } catch (QueryException $exception) {
                if (($exception->errorInfo[0] ?? null) === '23000') {
                    throw new BusinessRuleException('This supplier code is already in use.', 'reference_name_conflict');
                }
                throw $exception;
            }
            $audit->record($request->user()->id, 'supplier_saved', 'supplier', $id);

            return $id;
        }, 3);
    }

    private function setStatus(Request $request, CatalogueAudit $audit, string $table, string $type, int $id, string $itemColumn): void
    {
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $audit, $data, $table, $type, $id, $itemColumn): void {
            abort_unless(DB::table($table)->where('id', $id)->lockForUpdate()->exists(), 404);
            if (! $request->boolean('active') && DB::table('items')->where($itemColumn, $id)->where('active', true)->exists()) {
                throw new BusinessRuleException("Deactivate active items using this {$type} first.", 'reference_in_use');
            }
            DB::table($table)->where('id', $id)->update(['active' => $request->boolean('active'), 'updated_at' => now()]);
            $audit->record($request->user()->id, $request->boolean('active') ? "{$type}_activated" : "{$type}_deactivated", $type, $id, ['reason' => $data['reason']]);
        }, 3);
    }
}
