<?php

namespace App\Http\Controllers\Catalogue;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CataloguePageController
{
    public function index(Request $request, AuthorizationService $authorization): View
    {
        $user = $request->user();

        return view('catalogue.index', ['catalogueBootstrap' => [
            'currency' => DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR',
            'permissions' => [
                'create' => $authorization->allows($user, PermissionCode::CatalogueItemsCreate),
                'update' => $authorization->allows($user, PermissionCode::CatalogueItemsUpdate),
                'deactivate' => $authorization->allows($user, PermissionCode::CatalogueItemsDeactivate),
                'manageCategories' => $authorization->allows($user, PermissionCode::CatalogueCategoriesManage),
                'manageReferenceData' => $authorization->allows($user, PermissionCode::CatalogueReferenceDataManage),
                'viewPurchasePrices' => $authorization->allows($user, PermissionCode::CataloguePurchasePricesView),
                'manageSettings' => $authorization->allows($user, PermissionCode::CatalogueSettingsManage),
                'printStickers' => $authorization->allows($user, PermissionCode::CatalogueStickersPrint),
            ],
            'categories' => DB::table('categories')->orderBy('name')->get(['id', 'parent_id', 'name', 'active']),
            'brands' => DB::table('brands')->orderBy('name')->get(['id', 'name', 'active']),
            'units' => DB::table('units')->orderBy('code')->get(['id', 'code', 'name', 'allows_fractional', 'active']),
            'taxProfiles' => DB::table('tax_profiles')->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'suppliers' => DB::table('suppliers')->where('active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'active'])
                ->map(fn ($supplier): array => [
                    'id' => (int) $supplier->id,
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'active' => (bool) $supplier->active,
                ]),
        ]]);
    }
}
