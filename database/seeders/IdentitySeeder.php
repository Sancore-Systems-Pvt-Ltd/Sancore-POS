<?php

namespace Database\Seeders;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IdentitySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        foreach (PermissionCode::cases() as $permission) {
            $parts = explode('.', $permission->value);

            DB::table('permissions')->updateOrInsert(
                ['code' => $permission->value],
                [
                    'name' => Str::headline(str_replace('.', ' ', $permission->value)),
                    'category' => $parts[0],
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        $roles = [
            RoleCode::Administrator->value => [
                'name' => 'Administrator',
                'description' => 'Full system administration access.',
            ],
            RoleCode::StoreManager->value => [
                'name' => 'Store Manager',
                'description' => 'Manages assigned locations and registers.',
            ],
            RoleCode::Cashier->value => [
                'name' => 'Cashier',
                'description' => 'Posts sales at assigned registers.',
            ],
            RoleCode::Auditor->value => [
                'name' => 'Auditor',
                'description' => 'Read-only access to permitted records and audit evidence.',
            ],
            RoleCode::InventoryOfficer->value => [
                'name' => 'Inventory Officer',
                'description' => 'Maintains catalogue identities and inventory defaults.',
            ],
            RoleCode::AccountsOfficer->value => [
                'name' => 'Accounts Officer',
                'description' => 'Maintains customer, supplier, credit, and statement records.',
            ],
            RoleCode::PurchasingOfficer->value => [
                'name' => 'Purchasing Officer',
                'description' => 'Creates and issues purchase orders and prepares goods receipts.',
            ],
            RoleCode::ProtectedDataExporter->value => [
                'name' => 'Protected Data Exporter',
                'description' => 'Separate authorization for protected exports.',
            ],
        ];

        foreach ($roles as $code => $role) {
            DB::table('roles')->updateOrInsert(
                ['code' => $code],
                [
                    'name' => $role['name'],
                    'description' => $role['description'],
                    'system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        $this->syncRole(
            RoleCode::Administrator,
            array_map(
                static fn (PermissionCode $permission) => $permission->value,
                PermissionCode::cases(),
            ),
        );

        $this->syncRole(RoleCode::StoreManager, [
            PermissionCode::CatalogueStickersPrint->value,
            PermissionCode::OrganizationView->value,
            PermissionCode::OrganizationUpdate->value,
            PermissionCode::ScopesAssign->value,
            PermissionCode::LocationsCreate->value,
            PermissionCode::LocationsUpdate->value,
            PermissionCode::RegistersCreate->value,
            PermissionCode::RegistersUpdate->value,
            PermissionCode::StaffAssign->value,
            PermissionCode::TendersCreate->value,
            PermissionCode::TendersUpdate->value,
            PermissionCode::OpeningStockPost->value,
            PermissionCode::OpeningStockPriceEdit->value,
            PermissionCode::SetupSalesView->value,
            PermissionCode::SetupSalesPost->value,
            PermissionCode::ReceiptsPrint->value,
            PermissionCode::ApprovalsRequest->value,
            PermissionCode::PricingView->value,
            PermissionCode::PartiesView->value,
            PermissionCode::PartiesCustomersManage->value,
            PermissionCode::PartiesSuppliersManage->value,
            PermissionCode::PartiesCreditView->value,
            PermissionCode::PartiesStatementsView->value,
            PermissionCode::PurchasingView->value,
            PermissionCode::PurchaseOrdersIssue->value,
            PermissionCode::PurchaseOrdersCancel->value,
            PermissionCode::GoodsReceiptsOverageApprove->value,
            PermissionCode::GoodsReceiptsReverse->value,
            PermissionCode::BillingView->value,
            PermissionCode::SupplierBillsResolve->value,
            PermissionCode::SupplierBillsPost->value,
            PermissionCode::SupplierReturnsDispatch->value,
            PermissionCode::SupplierSettlementsReverse->value,
            PermissionCode::PosView->value,
            PermissionCode::PosCartManage->value,
            PermissionCode::PosComplete->value,
            PermissionCode::PosCustomersRegister->value,
            PermissionCode::SalesView->value,
            PermissionCode::SalesOrdersManage->value,
            PermissionCode::SalesInvoicesPost->value,
            PermissionCode::SalesInvoicesVoid->value,
            PermissionCode::SalesDispatchPost->value,
            PermissionCode::PaymentsView->value,
            PermissionCode::CustomerPaymentsCreate->value,
            PermissionCode::CustomerPaymentsAllocate->value,
            PermissionCode::CustomerPaymentsReverse->value,
            PermissionCode::ReturnsView->value,
            PermissionCode::ReturnsManage->value,
            PermissionCode::ReturnsApprove->value,
            PermissionCode::ReturnsReceive->value,
            PermissionCode::CreditsPost->value,
            PermissionCode::RefundsProcess->value,
            PermissionCode::CashMovementsManage->value,
            PermissionCode::SessionsView->value,
            PermissionCode::SessionsOpen->value,
            PermissionCode::SessionsClose->value,
            PermissionCode::SessionsReconcile->value,
            PermissionCode::InventoryView->value,
            PermissionCode::InventoryCountsManage->value,
            PermissionCode::InventoryAdjustmentsPost->value,
            PermissionCode::InventoryConditionsMove->value,
            PermissionCode::ValuationView->value,
            PermissionCode::ValuationAdjust->value,
            PermissionCode::PricesOverride->value,
            PermissionCode::DiscountsApply->value,
            PermissionCode::CreditSalesPost->value,
            PermissionCode::ApprovalsDecide->value,
            PermissionCode::ReceiptsReprint->value,
            PermissionCode::CostsView->value,
            PermissionCode::MarginsView->value,
        ]);

        $this->syncRole(RoleCode::Cashier, [
            PermissionCode::SetupSalesView->value,
            PermissionCode::SetupSalesPost->value,
            PermissionCode::ReceiptsPrint->value,
            PermissionCode::ApprovalsRequest->value,
            PermissionCode::PricingView->value,
            PermissionCode::PartiesView->value,
            PermissionCode::PartiesStatementsView->value,
            PermissionCode::PosView->value,
            PermissionCode::PosCartManage->value,
            PermissionCode::PosComplete->value,
            PermissionCode::PosCustomersRegister->value,
            PermissionCode::PaymentsView->value,
            PermissionCode::CustomerPaymentsCreate->value,
            PermissionCode::SessionsView->value,
            PermissionCode::SessionsOpen->value,
            PermissionCode::SessionsClose->value,
            PermissionCode::ReceiptsReprint->value,
        ]);

        $this->syncRole(RoleCode::Auditor, [
            PermissionCode::UsersView->value,
            PermissionCode::AuditView->value,
            PermissionCode::OrganizationView->value,
            PermissionCode::SetupSalesView->value,
            PermissionCode::ReportsView->value,
            PermissionCode::PricingView->value,
            PermissionCode::PartiesView->value,
            PermissionCode::PartiesCreditView->value,
            PermissionCode::PartiesStatementsView->value,
            PermissionCode::PurchasingView->value,
            PermissionCode::BillingView->value,
            PermissionCode::SalesView->value,
            PermissionCode::PaymentsView->value,
            PermissionCode::ReturnsView->value,
            PermissionCode::SessionsView->value,
            PermissionCode::InventoryView->value,
            PermissionCode::ValuationView->value,
        ]);

        $this->syncRole(RoleCode::InventoryOfficer, [
            PermissionCode::CatalogueView->value,
            PermissionCode::CatalogueStickersPrint->value,
            PermissionCode::CatalogueItemsCreate->value,
            PermissionCode::CatalogueItemsUpdate->value,
            PermissionCode::CatalogueItemsDeactivate->value,
            PermissionCode::CatalogueCategoriesManage->value,
            PermissionCode::CatalogueReferenceDataManage->value,
            PermissionCode::CataloguePurchasePricesView->value,
            PermissionCode::PurchasingView->value,
            PermissionCode::GoodsReceiptsCreate->value,
            PermissionCode::GoodsReceiptsStandaloneCreate->value,
            PermissionCode::GoodsReceiptsPost->value,
            PermissionCode::ReturnsView->value,
            PermissionCode::ReturnsReceive->value,
            PermissionCode::InventoryView->value,
            PermissionCode::InventoryCountsManage->value,
            PermissionCode::InventoryConditionsMove->value,
            PermissionCode::ValuationView->value,
        ]);

        $this->syncRole(RoleCode::AccountsOfficer, [
            PermissionCode::PartiesView->value,
            PermissionCode::PartiesCustomersManage->value,
            PermissionCode::PartiesSuppliersManage->value,
            PermissionCode::PartiesDuplicatesReview->value,
            PermissionCode::PartiesCreditView->value,
            PermissionCode::PartiesCreditManage->value,
            PermissionCode::PartiesStatementsView->value,
            PermissionCode::PricingView->value,
            PermissionCode::BillingView->value,
            PermissionCode::SupplierBillsCreate->value,
            PermissionCode::SupplierBillsResolve->value,
            PermissionCode::SupplierBillsPost->value,
            PermissionCode::SupplierPaymentsCreate->value,
            PermissionCode::VendorCreditsCreate->value,
            PermissionCode::VendorCreditsApply->value,
            PermissionCode::SupplierSettlementsReverse->value,
            PermissionCode::BillingAttachmentsManage->value,
            PermissionCode::SalesView->value,
            PermissionCode::SalesOrdersManage->value,
            PermissionCode::SalesInvoicesPost->value,
            PermissionCode::PaymentsView->value,
            PermissionCode::CustomerPaymentsCreate->value,
            PermissionCode::CustomerPaymentsAllocate->value,
            PermissionCode::CustomerPaymentsReverse->value,
            PermissionCode::ReturnsView->value,
            PermissionCode::CreditsPost->value,
            PermissionCode::ValuationView->value,
            PermissionCode::ValuationAdjust->value,
            PermissionCode::ValuationPeriodsManage->value,
            PermissionCode::CostsView->value,
        ]);

        $this->syncRole(RoleCode::PurchasingOfficer, [
            PermissionCode::CatalogueStickersPrint->value,
            PermissionCode::PurchasingView->value,
            PermissionCode::PurchaseOrdersCreate->value,
            PermissionCode::PurchaseOrdersUpdate->value,
            PermissionCode::PurchaseOrdersIssue->value,
            PermissionCode::PurchaseOrdersCancel->value,
            PermissionCode::GoodsReceiptsCreate->value,
            PermissionCode::GoodsReceiptsStandaloneCreate->value,
            PermissionCode::PurchasingAttachmentsManage->value,
            PermissionCode::CatalogueView->value,
            PermissionCode::CataloguePurchasePricesView->value,
            PermissionCode::PartiesView->value,
            PermissionCode::BillingView->value,
            PermissionCode::SupplierBillsCreate->value,
            PermissionCode::SupplierReturnsCreate->value,
        ]);

        $this->syncRole(RoleCode::ProtectedDataExporter, [
            PermissionCode::ReportsExport->value,
            PermissionCode::ProtectedDataExport->value,
        ]);

        $this->migrateLegacyAssignments();
        $this->assignConfiguredAdministrator();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function syncRole(RoleCode $roleCode, array $permissions): void
    {
        $roleId = DB::table('roles')
            ->where('code', $roleCode->value)
            ->value('id');

        DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->delete();

        $permissionIds = DB::table('permissions')
            ->whereIn('code', $permissions)
            ->pluck('id');

        $rows = $permissionIds
            ->map(fn (int $permissionId): array => [
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ])
            ->all();

        if ($rows !== []) {
            DB::table('role_permissions')->insert($rows);
        }
    }

    private function migrateLegacyAssignments(): void
    {
        if (Schema::hasTable('cashier_roles')) {
            $roleId = DB::table('roles')
                ->where('code', RoleCode::Cashier->value)
                ->value('id');

            foreach (DB::table('cashier_roles')->get() as $assignment) {
                DB::table('role_assignments')->updateOrInsert(
                    [
                        'user_id' => $assignment->user_id,
                        'role_id' => $roleId,
                    ],
                    [
                        'assigned_by' => $assignment->assigned_by,
                        'assigned_at' => $assignment->assigned_at,
                    ],
                );
            }
        }

        if (Schema::hasTable('store_manager_roles')) {
            $roleId = DB::table('roles')
                ->where('code', RoleCode::StoreManager->value)
                ->value('id');

            foreach (DB::table('store_manager_roles')->get() as $assignment) {
                DB::table('role_assignments')->updateOrInsert(
                    [
                        'user_id' => $assignment->user_id,
                        'role_id' => $roleId,
                    ],
                    [
                        'assigned_by' => null,
                        'assigned_at' => now(),
                    ],
                );
            }
        }
    }

    private function assignConfiguredAdministrator(): void
    {
        $email = config('organization.setup_admin_email');

        if (! is_string($email) || $email === '') {
            return;
        }

        $userId = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [strtolower($email)])
            ->value('id');

        if ($userId === null) {
            return;
        }

        $roleId = DB::table('roles')
            ->where('code', RoleCode::Administrator->value)
            ->value('id');

        DB::table('role_assignments')->updateOrInsert(
            [
                'user_id' => $userId,
                'role_id' => $roleId,
            ],
            [
                'assigned_by' => null,
                'assigned_at' => now(),
            ],
        );
    }
}
