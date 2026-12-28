<?php

use App\Http\Controllers\Administration\AttachmentController;
use App\Http\Controllers\Administration\AuditController;
use App\Http\Controllers\Administration\NotificationController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Billing\BillingController;
use App\Http\Controllers\Catalogue\BarcodeController;
use App\Http\Controllers\Catalogue\CataloguePageController;
use App\Http\Controllers\Catalogue\CatalogueSettingsController;
use App\Http\Controllers\Catalogue\CategoryController;
use App\Http\Controllers\Catalogue\IdentifierController;
use App\Http\Controllers\Catalogue\ItemController;
use App\Http\Controllers\Catalogue\ItemStatusController;
use App\Http\Controllers\Catalogue\ProductImageController;
use App\Http\Controllers\Catalogue\ReferenceDataController;
use App\Http\Controllers\Catalogue\StickerController;
use App\Http\Controllers\Catalogue\VariantController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Data\DataManagementController;
use App\Http\Controllers\Data\ItemImportController;
use App\Http\Controllers\Data\OpeningDueImportController;
use App\Http\Controllers\Data\OpeningDueTemplateController;
use App\Http\Controllers\Data\OpeningStockImportController;
use App\Http\Controllers\Data\PartyExportController;
use App\Http\Controllers\Data\PartyImportController;
use App\Http\Controllers\Data\PortableExportController;
use App\Http\Controllers\Identity\ApprovalController;
use App\Http\Controllers\Identity\IdentityController;
use App\Http\Controllers\Identity\TwoFactorController;
use App\Http\Controllers\Inventory\InventoryController;
use App\Http\Controllers\Parties\CustomerHistoryController;
use App\Http\Controllers\Parties\PartyController;
use App\Http\Controllers\Payments\CustomerPaymentController;
use App\Http\Controllers\POS\PosController;
use App\Http\Controllers\Pricing\PricingController;
use App\Http\Controllers\Purchasing\PurchasingController;
use App\Http\Controllers\Reporting\AnalysisReportController;
use App\Http\Controllers\Reporting\AsyncExportController;
use App\Http\Controllers\Reporting\FinanceRegisterController;
use App\Http\Controllers\Reporting\GrossProfitController;
use App\Http\Controllers\Reporting\ImportJobReportController;
use App\Http\Controllers\Reporting\InventoryReportController;
use App\Http\Controllers\Reporting\InvoiceRegisterController;
use App\Http\Controllers\Reporting\OperationalRegisterController;
use App\Http\Controllers\Reporting\PartyAgingController;
use App\Http\Controllers\Reporting\PrintReportController;
use App\Http\Controllers\Reporting\ReorderAgingController;
use App\Http\Controllers\Reporting\ReportCatalogueController;
use App\Http\Controllers\Reporting\ReportExportController;
use App\Http\Controllers\Reporting\ReportViewController;
use App\Http\Controllers\Reporting\SalesReportController;
use App\Http\Controllers\Reporting\SalesSummaryController;
use App\Http\Controllers\Reporting\StockMovementReportController;
use App\Http\Controllers\Reporting\StockSummaryController;
use App\Http\Controllers\Reporting\TenderReconciliationController;
use App\Http\Controllers\Returns\CustomerReturnController;
use App\Http\Controllers\Sales\InvoiceDocumentController;
use App\Http\Controllers\Sales\SalesController;
use App\Http\Controllers\Sessions\CashSessionController;
use App\Http\Controllers\Valuation\ValuationController;
use App\Organization\Http\ReceiptPrintCheckController;
use App\Organization\Http\SetupController;
use App\Organization\Http\SetupPostingController;
use App\Organization\Http\SetupSessionController;
use App\Organization\Http\StaffAssignmentController;
use Illuminate\Support\Facades\Route;

Route::get('/', DashboardController::class)
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->name('home');

Route::get('/reports/sales.csv', SalesReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:reports.export'])
    ->name('reports.sales.csv');

Route::get('/reports', ReportCatalogueController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.index');

Route::get('/reports/view/{report}', ReportViewController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.show');

Route::get('/reports/inventory', InventoryReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.inventory');

Route::get('/reports/sales', SalesSummaryController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.sales');

Route::get('/reports/aging/{party}', PartyAgingController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:parties.statements.view'])
    ->name('reports.aging');

Route::get('/reports/invoices', InvoiceRegisterController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.invoices');

Route::get('/reports/import-jobs', ImportJobReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('reports.import-jobs');

Route::get('/reports/analysis/{type}', AnalysisReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.analysis');

Route::get('/reports/stock', StockSummaryController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.stock');

Route::get('/reports/stock-movement', StockMovementReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.stock-movement');

Route::get('/reports/tender-reconciliation', TenderReconciliationController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:sessions.view'])
    ->name('reports.tender-reconciliation');

Route::get('/reports/reorder-aging', ReorderAgingController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.reorder-aging');

Route::get('/reports/register/{type}', OperationalRegisterController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.register');

Route::get('/reports/gross-profit', GrossProfitController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.gross-profit');

Route::get('/reports/finance/{type}', FinanceRegisterController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:parties.statements.view'])
    ->name('reports.finance');

Route::get('/reports/export/{report}', ReportExportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:reports.export'])
    ->name('reports.export');

Route::get('/reports/export-jobs/{exportId}', [ReportExportController::class, 'download'])
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view', 'permission:reports.export'])
    ->whereUuid('exportId')
    ->name('reports.export.download');

Route::get('/exports/{export}', [AsyncExportController::class, 'show'])
    ->middleware(['auth', 'identity.active', 'identity.session'])->whereUuid('export')->name('exports.show');
Route::get('/exports/{export}/download', [AsyncExportController::class, 'download'])
    ->middleware(['auth', 'identity.active', 'identity.session'])->whereUuid('export')->name('exports.download');

Route::get('/reports/print/{report}', PrintReportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:reports.view'])
    ->name('reports.print');

Route::get('/data', DataManagementController::class)
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->name('data.index');

Route::post('/data/import/opening-dues', OpeningDueImportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('data.import.opening-dues');

Route::get('/data/import/opening-dues/template', OpeningDueTemplateController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('data.import.opening-dues.template');

Route::get('/data/export/parties', PartyExportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:protected_data.export'])
    ->name('data.export.parties');

Route::post('/data/import/opening-stock', OpeningStockImportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('data.import.opening-stock');

Route::post('/data/import/parties', PartyImportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('data.import.parties');

Route::post('/data/import/items', ItemImportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->name('data.import.items');

Route::get('/data/export/{dataset}', PortableExportController::class)
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:protected_data.export'])
    ->name('data.export.dataset');

Route::view('/about', 'welcome')->name('about');

Route::get('/login', [SetupSessionController::class, 'create'])->name('login');
Route::post('/login', [SetupSessionController::class, 'store'])
    ->middleware('throttle:10,1')->name('login.store');
Route::post('/logout', [SetupSessionController::class, 'destroy'])
    ->middleware(['auth', 'identity.active'])->name('logout');
Route::get('/two-factor-challenge', [SetupSessionController::class, 'challenge'])->name('two-factor.challenge');
Route::post('/two-factor-challenge', [SetupSessionController::class, 'verifyChallenge'])
    ->middleware('throttle:10,1')->name('two-factor.verify');

Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::prefix('identity')->name('identity.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [IdentityController::class, 'index'])
            ->middleware('permission:identity.users.view')->name('index');
        Route::post('/users', [IdentityController::class, 'store'])
            ->middleware('permission:identity.users.create')->name('users.store');
        Route::patch('/users/{user}/status', [IdentityController::class, 'status'])
            ->whereNumber('user')->name('users.status');
        Route::post('/roles', [IdentityController::class, 'role'])
            ->middleware('permission:identity.roles.assign')->name('roles.update');
        Route::delete('/sessions/{session}', [IdentityController::class, 'revokeSession'])
            ->middleware('permission:identity.sessions.revoke')->name('sessions.revoke');
        Route::get('/two-factor', [TwoFactorController::class, 'show'])->name('two-factor.show');
        Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])->name('two-factor.enable');
        Route::delete('/two-factor', [TwoFactorController::class, 'destroy'])->name('two-factor.destroy');
    });

Route::prefix('approvals')->name('approvals.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [ApprovalController::class, 'index'])->name('index');
        Route::post('/', [ApprovalController::class, 'store'])
            ->middleware('permission:approvals.request')->name('store');
        Route::patch('/{approval}', [ApprovalController::class, 'decide'])
            ->whereNumber('approval')->middleware('permission:approvals.decide')->name('decide');
    });

Route::prefix('setup')
    ->name('organization.')
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->group(function () {
        Route::get('/', [SetupController::class, 'show'])->name('show');
        Route::patch('/settings', [SetupController::class, 'saveSettings'])
            ->middleware('permission:organization.update')->name('settings');
        Route::post('/locations', [SetupController::class, 'storeLocation'])
            ->middleware('permission:organization.locations.create')->name('locations.store');
        Route::patch('/locations/{location}', [SetupController::class, 'updateLocation'])
            ->middleware('permission:organization.locations.update')->whereNumber('location')->name('locations.update');
        Route::post('/registers', [SetupController::class, 'storeRegister'])
            ->middleware('permission:organization.registers.create')->name('registers.store');
        Route::patch('/registers/{register}', [SetupController::class, 'updateRegister'])
            ->middleware('permission:organization.registers.update')->whereNumber('register')->name('registers.update');
        Route::match(['POST', 'DELETE'], '/staff-assignments', [StaffAssignmentController::class, 'update'])
            ->middleware('permission:identity.scopes.assign')->name('staff-assignments');
        Route::post('/tenders', [SetupController::class, 'storeTender'])
            ->middleware('permission:organization.tenders.create')->name('tenders.store');
        Route::patch('/tenders/{tender}', [SetupController::class, 'updateTender'])
            ->middleware('permission:organization.tenders.update')->whereNumber('tender')->name('tenders.update');
        Route::get('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'show'])
            ->middleware('permission:receipts.print')->whereNumber('register')->name('test-receipt.show');
        Route::post('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'store'])
            ->middleware('permission:receipts.print')->whereNumber('register')->name('test-receipt.store');
        Route::post('/cashier-role', [SetupPostingController::class, 'role'])
            ->middleware('permission:identity.roles.assign')->name('cashier-role');
        Route::post('/opening-stock', [SetupPostingController::class, 'opening'])
            ->middleware('permission:inventory.opening_stock.post')->name('opening-stock');
        Route::patch('/opening-stock/{stock}/price', [SetupPostingController::class, 'price'])
            ->middleware('permission:inventory.opening_stock.price.edit')->whereNumber('stock')->name('opening-stock.price');
    });

Route::prefix('sample-sales')->name('setup-sales.')
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:post-setup-sale'])
    ->group(function () {
        Route::get('/', [SetupPostingController::class, 'show'])->name('show');
        Route::post('/', [SetupPostingController::class, 'store'])
            ->middleware('permission:sales.setup.post')->name('store');
        Route::get('/{sale}', [SetupPostingController::class, 'receipt'])
            ->middleware('permission:sales.setup.view')->whereNumber('sale')->name('receipt');
    });

Route::prefix('catalogue/stickers')->name('stickers.')
    ->middleware(['auth', 'identity.active', 'identity.session', 'permission:catalogue.stickers.print'])
    ->group(function () {
        Route::get('/', [StickerController::class, 'index'])->name('index');
        Route::get('/print', [StickerController::class, 'print'])->name('print');
    });

Route::prefix('catalogue')->name('catalogue.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [CataloguePageController::class, 'index'])
            ->middleware('permission:catalogue.view')->name('index');
        Route::get('/barcodes/resolve', BarcodeController::class)
            ->middleware('permission:catalogue.view')->name('barcodes.resolve');
        Route::patch('/items/{item}/model', [ItemController::class, 'updateModel'])
            ->middleware('permission:catalogue.items.update')->whereNumber('item')->name('items.model');
        Route::get('/items', [ItemController::class, 'index'])
            ->middleware('permission:catalogue.view')->name('items.index');
        Route::post('/items', [ItemController::class, 'store'])
            ->middleware('permission:catalogue.items.create')->name('items.store');
        Route::get('/items/{item}', [ItemController::class, 'show'])
            ->middleware('permission:catalogue.view')->whereNumber('item')->name('items.show');
        Route::patch('/items/{item}', [ItemController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('item')->name('items.update');
        Route::patch('/items/{item}/status', [ItemStatusController::class, 'update'])
            ->middleware('permission:catalogue.items.deactivate')->whereNumber('item')->name('items.status');
        Route::post('/items/{item}/variants', [VariantController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('item')->name('variants.store');
        Route::patch('/variants/{variant}', [VariantController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('variants.update');
        Route::post('/variants/{variant}/identifiers', [IdentifierController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('identifiers.store');
        Route::patch('/identifiers/{identifier}', [IdentifierController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('identifier')->name('identifiers.update');
        Route::post('/variants/{variant}/images', [ProductImageController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('images.store');
        Route::get('/images/{image}/content', [ProductImageController::class, 'show'])
            ->middleware('permission:catalogue.view')->whereNumber('image')->name('images.show');
        Route::delete('/images/{image}', [ProductImageController::class, 'destroy'])
            ->middleware('permission:catalogue.items.update')->whereNumber('image')->name('images.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])
            ->middleware('permission:catalogue.view')->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])
            ->middleware('permission:catalogue.categories.manage')->name('categories.store');
        Route::patch('/categories/{category}', [CategoryController::class, 'update'])
            ->middleware('permission:catalogue.categories.manage')->whereNumber('category')->name('categories.update');
        Route::patch('/categories/{category}/status', [CategoryController::class, 'status'])
            ->middleware('permission:catalogue.categories.manage')->whereNumber('category')->name('categories.status');

        Route::get('/brands', [ReferenceDataController::class, 'brands'])
            ->middleware('permission:catalogue.view')->name('brands.index');
        Route::post('/brands', [ReferenceDataController::class, 'storeBrand'])
            ->middleware('permission:catalogue.reference_data.manage')->name('brands.store');
        Route::patch('/brands/{brand}', [ReferenceDataController::class, 'updateBrand'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('brand')->name('brands.update');
        Route::patch('/brands/{brand}/status', [ReferenceDataController::class, 'brandStatus'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('brand')->name('brands.status');

        Route::get('/units', [ReferenceDataController::class, 'units'])
            ->middleware('permission:catalogue.view')->name('units.index');
        Route::post('/units', [ReferenceDataController::class, 'storeUnit'])
            ->middleware('permission:catalogue.reference_data.manage')->name('units.store');
        Route::patch('/units/{unit}', [ReferenceDataController::class, 'updateUnit'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('unit')->name('units.update');
        Route::patch('/units/{unit}/status', [ReferenceDataController::class, 'unitStatus'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('unit')->name('units.status');

        Route::get('/suppliers', [ReferenceDataController::class, 'suppliers'])
            ->middleware('permission:catalogue.view')->name('suppliers.index');
        Route::post('/suppliers', [ReferenceDataController::class, 'storeSupplier'])
            ->middleware('permission:catalogue.reference_data.manage')->name('suppliers.store');
        Route::patch('/suppliers/{supplier}', [ReferenceDataController::class, 'updateSupplier'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('supplier')->name('suppliers.update');
        Route::patch('/suppliers/{supplier}/status', [ReferenceDataController::class, 'supplierStatus'])
            ->middleware('permission:catalogue.reference_data.manage')->whereNumber('supplier')->name('suppliers.status');

        Route::get('/settings', [CatalogueSettingsController::class, 'show'])
            ->middleware('permission:catalogue.view')->name('settings.show');
        Route::patch('/settings', [CatalogueSettingsController::class, 'update'])
            ->middleware('permission:catalogue.settings.manage')->name('settings.update');
    });

Route::prefix('pricing')->name('pricing.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [PricingController::class, 'index'])
            ->middleware('permission:pricing.view')->name('index');
        Route::post('/quote', [PricingController::class, 'quote'])
            ->middleware('permission:pricing.view')->name('quote');
        Route::post('/price-lists', [PricingController::class, 'storeList'])
            ->middleware('permission:pricing.price_lists.manage')->name('price-lists.store');
        Route::patch('/price-lists/{priceList}', [PricingController::class, 'updateList'])
            ->middleware('permission:pricing.price_lists.manage')->whereNumber('priceList')->name('price-lists.update');
        Route::post('/entries', [PricingController::class, 'storeEntry'])
            ->middleware('permission:pricing.price_lists.manage')->name('entries.store');
        Route::patch('/entries/{priceEntry}', [PricingController::class, 'updateEntry'])
            ->middleware('permission:pricing.price_lists.manage')->whereNumber('priceEntry')->name('entries.update');
        Route::post('/tax-profiles', [PricingController::class, 'storeTaxProfile'])
            ->middleware('permission:pricing.taxes.manage')->name('tax-profiles.store');
        Route::patch('/tax-profiles/{taxProfile}', [PricingController::class, 'updateTaxProfile'])
            ->middleware('permission:pricing.taxes.manage')->whereNumber('taxProfile')->name('tax-profiles.update');
        Route::post('/tax-profiles/{taxProfile}/rates', [PricingController::class, 'storeTaxRate'])
            ->middleware('permission:pricing.taxes.manage')->whereNumber('taxProfile')->name('tax-rates.store');
        Route::patch('/tax-rates/{taxRate}', [PricingController::class, 'updateTaxRate'])
            ->middleware('permission:pricing.taxes.manage')->whereNumber('taxRate')->name('tax-rates.update');
        Route::post('/tax-exemptions', [PricingController::class, 'storeExemption'])
            ->middleware('permission:pricing.taxes.manage')->name('tax-exemptions.store');
        Route::patch('/tax-exemptions/{taxExemption}', [PricingController::class, 'updateExemption'])
            ->middleware('permission:pricing.taxes.manage')->whereNumber('taxExemption')->name('tax-exemptions.update');
        Route::post('/charges', [PricingController::class, 'storeCharge'])
            ->middleware('permission:pricing.charges.manage')->name('charges.store');
        Route::patch('/charges/{charge}', [PricingController::class, 'updateCharge'])
            ->middleware('permission:pricing.charges.manage')->whereNumber('charge')->name('charges.update');
    });

Route::prefix('parties')->name('parties.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [PartyController::class, 'index'])
            ->middleware('permission:parties.view')->name('index');
        Route::post('/', [PartyController::class, 'store'])
            ->middleware('permission:parties.customers.manage')->name('store');
        Route::patch('/{party}/status', [PartyController::class, 'status'])
            ->middleware('permission:parties.customers.manage')->whereNumber('party')->name('status');
        Route::post('/{party}/customers', [PartyController::class, 'customer'])
            ->middleware('permission:parties.customers.manage')->whereNumber('party')->name('customers.store');
        Route::post('/{party}/suppliers', [PartyController::class, 'supplier'])
            ->middleware('permission:parties.suppliers.manage')->whereNumber('party')->name('suppliers.store');
        Route::post('/{party}/contacts', [PartyController::class, 'contact'])
            ->middleware('permission:parties.customers.manage')->whereNumber('party')->name('contacts.store');
        Route::post('/{party}/addresses', [PartyController::class, 'address'])
            ->middleware('permission:parties.customers.manage')->whereNumber('party')->name('addresses.store');
        Route::post('/customers/{customer}/credit-policies', [PartyController::class, 'creditPolicy'])
            ->middleware('permission:parties.credit.manage')->whereNumber('customer')->name('credit-policies.store');
        Route::post('/customers/{customer}/anonymize', [PartyController::class, 'anonymize'])
            ->middleware(['can:manage-organization', 'permission:parties.customers.manage'])
            ->whereNumber('customer')->name('customers.anonymize');
        Route::post('/customers/{customer}/price-lists', [PartyController::class, 'assignPriceList'])
            ->middleware(['permission:parties.customers.manage', 'permission:pricing.price_lists.manage'])
            ->whereNumber('customer')->name('price-lists.store');
        Route::get('/customers/{customer}/statement', [PartyController::class, 'receivableStatement'])
            ->middleware('permission:parties.statements.view')->whereNumber('customer')->name('customers.statement');
        Route::get('/suppliers/{supplier}/statement', [PartyController::class, 'payableStatement'])
            ->middleware('permission:parties.statements.view')->whereNumber('supplier')->name('suppliers.statement');
    });

Route::prefix('purchasing')->name('purchasing.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [PurchasingController::class, 'index'])->middleware('permission:purchasing.view')->name('index');
        Route::post('/orders', [PurchasingController::class, 'storeOrder'])->middleware('permission:purchasing.orders.create')->name('orders.store');
        Route::patch('/orders/{order}', [PurchasingController::class, 'updateOrder'])->middleware('permission:purchasing.orders.update')->whereNumber('order')->name('orders.update');
        Route::post('/orders/{order}/issue', [PurchasingController::class, 'issueOrder'])->middleware('permission:purchasing.orders.issue')->whereNumber('order')->name('orders.issue');
        Route::post('/orders/{order}/cancel', [PurchasingController::class, 'cancelOrder'])->middleware('permission:purchasing.orders.cancel')->whereNumber('order')->name('orders.cancel');
        Route::post('/orders/{order}/attachments', [PurchasingController::class, 'storeAttachment'])->middleware('permission:purchasing.attachments.manage')->whereNumber('order')->name('orders.attachments.store');
        Route::get('/attachments/{attachment}', [PurchasingController::class, 'downloadAttachment'])->middleware('permission:purchasing.view')->whereNumber('attachment')->name('attachments.download');
        Route::post('/receipts', [PurchasingController::class, 'storeReceipt'])->middleware('permission:purchasing.receipts.create')->name('receipts.store');
        Route::post('/receipt-lines/{line}/approve-overage', [PurchasingController::class, 'approveOverage'])->middleware('permission:purchasing.receipts.overage.approve')->whereNumber('line')->name('receipts.overage.approve');
        Route::post('/receipts/{receipt}/post', [PurchasingController::class, 'postReceipt'])->middleware('permission:purchasing.receipts.post')->whereNumber('receipt')->name('receipts.post');
        Route::post('/receipts/{receipt}/reverse', [PurchasingController::class, 'reverseReceipt'])->middleware('permission:purchasing.receipts.reverse')->whereNumber('receipt')->name('receipts.reverse');
    });

Route::prefix('billing')->name('billing.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [BillingController::class, 'index'])->middleware('permission:billing.view')->name('index');
        Route::post('/bills', [BillingController::class, 'storeBill'])->middleware('permission:billing.bills.create')->name('bills.store');
        Route::post('/bills/{bill}/resolve', [BillingController::class, 'resolveBill'])->middleware('permission:billing.bills.resolve')->whereNumber('bill')->name('bills.resolve');
        Route::post('/bills/{bill}/post', [BillingController::class, 'postBill'])->middleware('permission:billing.bills.post')->whereNumber('bill')->name('bills.post');
        Route::post('/bills/{bill}/attachments', [BillingController::class, 'storeAttachment'])->middleware('permission:billing.attachments.manage')->whereNumber('bill')->name('bills.attachments.store');
        Route::get('/attachments/{attachment}', [BillingController::class, 'downloadAttachment'])->middleware('permission:billing.view')->whereNumber('attachment')->name('attachments.download');
        Route::post('/payments', [BillingController::class, 'storePayment'])->middleware('permission:billing.payments.create')->name('payments.store');
        Route::post('/payments/{payment}/allocate-advance', [BillingController::class, 'applyAdvance'])->middleware('permission:billing.payments.create')->whereNumber('payment')->name('payments.allocate-advance');
        Route::post('/returns', [BillingController::class, 'storeReturn'])->middleware('permission:billing.returns.create')->name('returns.store');
        Route::post('/returns/{supplierReturn}/dispatch', [BillingController::class, 'dispatchReturn'])->middleware('permission:billing.returns.dispatch')->whereNumber('supplierReturn')->name('returns.dispatch');
        Route::post('/credits', [BillingController::class, 'storeCredit'])->middleware('permission:billing.credits.create')->name('credits.store');
        Route::post('/credits/{credit}/apply', [BillingController::class, 'applyCredit'])->middleware('permission:billing.credits.apply')->whereNumber('credit')->name('credits.apply');
        Route::post('/credits/{credit}/refund', [BillingController::class, 'refundCredit'])->middleware('permission:billing.credits.apply')->whereNumber('credit')->name('credits.refund');
        Route::post('/settlements/{type}/{id}/reverse', [BillingController::class, 'reverseSettlement'])->middleware('permission:billing.settlements.reverse')->whereNumber('id')->name('settlements.reverse');
    });

Route::prefix('pos')->name('pos.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [PosController::class, 'index'])->middleware('permission:pos.view')->name('index');
        Route::view('/devices', 'pos.devices')->middleware('permission:pos.view')->name('devices');
        Route::get('/items', [PosController::class, 'items'])->middleware('permission:pos.view')->name('items');
        Route::get('/items/lookup', [PosController::class, 'lookup'])->middleware('permission:pos.view')->name('items.lookup');
        Route::get('/carts', [PosController::class, 'carts'])->middleware('permission:pos.cart.manage')->name('carts.index');
        Route::post('/carts', [PosController::class, 'hold'])->middleware('permission:pos.cart.manage')->name('carts.hold');
        Route::get('/carts/{cart}', [PosController::class, 'recall'])->middleware('permission:pos.cart.manage')->whereNumber('cart')->name('carts.recall');
        Route::delete('/carts/{cart}', [PosController::class, 'discard'])->middleware('permission:pos.cart.manage')->whereNumber('cart')->name('carts.discard');
        Route::post('/quote', [PosController::class, 'quote'])->middleware('permission:pos.view')->name('quote');
        Route::post('/complete', [PosController::class, 'complete'])->middleware('permission:pos.complete')->name('complete');
        Route::get('/completions/{key}', [PosController::class, 'completion'])->middleware('permission:pos.complete')->whereUuid('key')->name('completions.show');
        Route::get('/customers', [PosController::class, 'searchCustomers'])->middleware('permission:pos.view')->name('customers.search');
        Route::post('/customers', [PosController::class, 'registerCustomer'])->middleware('permission:pos.customers.register')->name('customers.register');
        Route::get('/customers/{customer}/funds', [PosController::class, 'customerFunds'])->middleware('permission:pos.complete')->whereNumber('customer')->name('customers.funds');
        Route::get('/credit-notes', [PosController::class, 'creditNote'])->middleware('permission:pos.complete')->name('credit-notes');
        Route::post('/receipts/{invoice}/prints', [PosController::class, 'print'])->middleware('permission:receipts.print')->whereNumber('invoice')->name('receipts.print');
        Route::get('/receipts/{invoice}', [PosController::class, 'receipt'])->middleware('permission:receipts.print')->whereNumber('invoice')->name('receipts.show');
    });

Route::prefix('sales')->name('sales.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [SalesController::class, 'index'])->middleware('permission:sales.view')->name('index');
        Route::post('/orders', [SalesController::class, 'storeOrder'])->middleware('permission:sales.orders.manage')->name('orders.store');
        Route::post('/orders/{order}/confirm', [SalesController::class, 'confirm'])->middleware('permission:sales.orders.manage')->whereNumber('order')->name('orders.confirm');
        Route::post('/orders/{order}/invoice', [SalesController::class, 'invoice'])->middleware('permission:sales.invoices.post')->whereNumber('order')->name('orders.invoice');
        Route::post('/dispatches', [SalesController::class, 'dispatch'])->middleware('permission:sales.dispatch.post')->name('dispatches.store');
        Route::post('/invoices/{invoice}/void', [SalesController::class, 'voidInvoice'])->middleware('permission:sales.invoices.void')->whereNumber('invoice')->name('invoices.void');
        Route::post('/orders/{order}/cancel', [SalesController::class, 'cancel'])->middleware('permission:sales.orders.manage')->whereNumber('order')->name('orders.cancel');
        Route::get('/orders/create', [SalesController::class, 'create'])->middleware('permission:sales.orders.manage')->name('orders.create');
        Route::get('/orders/{order}', [SalesController::class, 'show'])->middleware('permission:sales.view')->whereNumber('order')->name('orders.show');
        Route::get('/orders/{order}/edit', [SalesController::class, 'edit'])->middleware('permission:sales.orders.manage')->whereNumber('order')->name('orders.edit');
        Route::put('/orders/{order}', [SalesController::class, 'updateOrder'])->middleware('permission:sales.orders.manage')->whereNumber('order')->name('orders.update');
        Route::post('/orders/{order}/reserve', [SalesController::class, 'reserve'])->middleware('permission:sales.orders.manage')->whereNumber('order')->name('orders.reserve');
        Route::post('/orders/{order}/pack', [SalesController::class, 'pack'])->middleware('permission:sales.dispatch.post')->whereNumber('order')->name('orders.pack');
        Route::post('/fulfillments/{fulfillment}/delivery', [SalesController::class, 'delivery'])->middleware('permission:sales.dispatch.post')->whereNumber('fulfillment')->name('fulfillments.delivery');
        Route::get('/fulfillment-attachments/{attachment}', [SalesController::class, 'attachment'])->middleware('permission:sales.view')->whereNumber('attachment')->name('fulfillments.attachments.show');
    });

Route::prefix('payments')->name('payments.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [CustomerPaymentController::class, 'index'])->middleware('permission:payments.view')->name('index');
        Route::post('/', [CustomerPaymentController::class, 'store'])->middleware('permission:payments.customer.create')->name('store');
        Route::post('/{payment}/allocate', [CustomerPaymentController::class, 'allocate'])->middleware('permission:payments.customer.allocate')->whereNumber('payment')->name('allocate');
        Route::post('/{payment}/reverse', [CustomerPaymentController::class, 'reverse'])->middleware('permission:payments.customer.reverse')->whereNumber('payment')->name('reverse');
        Route::get('/create', [CustomerPaymentController::class, 'create'])->middleware('permission:payments.customer.create')->name('create');
        Route::get('/{payment}', [CustomerPaymentController::class, 'show'])->middleware('permission:payments.view')->whereNumber('payment')->name('show');
        Route::post('/allocations/{allocation}/unapply', [CustomerPaymentController::class, 'unapply'])->middleware('permission:payments.customer.allocate')->whereNumber('allocation')->name('allocations.unapply');
    });

Route::prefix('returns')->name('returns.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [CustomerReturnController::class, 'index'])->middleware('permission:returns.view')->name('index');
        Route::get('/create', [CustomerReturnController::class, 'create'])->middleware('permission:returns.manage')->name('create');
        Route::get('/{return}', [CustomerReturnController::class, 'show'])->middleware('permission:returns.view')->whereNumber('return')->name('show');
        Route::post('/', [CustomerReturnController::class, 'store'])->middleware('permission:returns.manage')->name('store');
        Route::post('/financial-credits', [CustomerReturnController::class, 'financialCredit'])->middleware('permission:returns.credits.post')->name('credits.financial');
        Route::post('/{return}/approve', [CustomerReturnController::class, 'approve'])->middleware('permission:returns.approve')->whereNumber('return')->name('approve');
        Route::post('/{return}/void', [CustomerReturnController::class, 'void'])->middleware('permission:returns.manage')->whereNumber('return')->name('void');
        Route::post('/{return}/receive', [CustomerReturnController::class, 'receive'])->middleware('permission:returns.receive')->whereNumber('return')->name('receive');
        Route::post('/credits/{credit}/refund', [CustomerReturnController::class, 'refund'])->middleware('permission:refunds.process')->whereNumber('credit')->name('refund');
        Route::post('/refunds/{refund}/status', [CustomerReturnController::class, 'refundStatus'])->middleware('permission:refunds.process')->whereNumber('refund')->name('refunds.status');
        Route::post('/{return}/exchange', [CustomerReturnController::class, 'exchange'])->middleware('permission:returns.manage')->whereNumber('return')->name('exchange');
    });

Route::prefix('sessions')->name('sessions.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [CashSessionController::class, 'index'])->middleware('permission:sessions.view')->name('index');
        Route::post('/', [CashSessionController::class, 'open'])->middleware('permission:sessions.open')->name('open');
        Route::get('/{session}', [CashSessionController::class, 'show'])->middleware('permission:sessions.view')->whereNumber('session')->name('show');
        Route::get('/{session}/report', [CashSessionController::class, 'report'])->middleware('permission:sessions.view')->whereNumber('session')->name('report');
        // The service allows the session cashier (with a consumed approval) or a cash manager; see CashSessionService::recordMovement.
        Route::post('/{session}/movements', [CashSessionController::class, 'movement'])->middleware('permission:sessions.view')->whereNumber('session')->name('movements.store');
        Route::post('/{session}/count', [CashSessionController::class, 'count'])->middleware('permission:sessions.close')->whereNumber('session')->name('count');
        Route::post('/{session}/close', [CashSessionController::class, 'close'])->middleware('permission:sessions.close')->whereNumber('session')->name('close');
        Route::post('/{session}/reconcile', [CashSessionController::class, 'reconcile'])->middleware('permission:sessions.reconcile')->whereNumber('session')->name('reconcile');
    });

Route::prefix('inventory')->name('inventory.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [InventoryController::class, 'index'])->middleware('permission:inventory.view')->name('index');
        Route::get('/items/{variant}', [InventoryController::class, 'item'])->middleware('permission:inventory.view')->whereNumber('variant')->name('items.show');
        Route::get('/movements/{movement}', [InventoryController::class, 'movement'])->middleware('permission:inventory.view')->whereNumber('movement')->name('movements.show');
        Route::get('/serials/{holding}', [InventoryController::class, 'serial'])->middleware('permission:inventory.view')->whereNumber('holding')->name('serials.show');
        Route::get('/counts/{count}', [InventoryController::class, 'count'])->middleware('permission:inventory.view')->whereNumber('count')->name('counts.show');
        Route::post('/counts', [InventoryController::class, 'createCount'])->middleware('permission:inventory.counts.manage')->name('counts.store');
        Route::put('/counts/{count}', [InventoryController::class, 'enterCount'])->middleware('permission:inventory.counts.manage')->whereNumber('count')->name('counts.update');
        Route::post('/counts/{count}/approve', [InventoryController::class, 'approveCount'])->middleware('permission:inventory.adjustments.post')->whereNumber('count')->name('counts.approve');
        Route::post('/counts/{count}/post', [InventoryController::class, 'postCount'])->middleware('permission:inventory.adjustments.post')->whereNumber('count')->name('counts.post');
        Route::post('/condition-movements', [InventoryController::class, 'moveCondition'])->middleware('permission:inventory.conditions.move')->name('conditions.move');
    });

Route::prefix('valuation')->name('valuation.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [ValuationController::class, 'index'])->middleware('permission:valuation.view')->name('index');
        Route::get('/items/{variant}', [ValuationController::class, 'item'])->middleware('permission:valuation.view')->whereNumber('variant')->name('items.show');
        Route::get('/layers/{type}/{layer}', [ValuationController::class, 'layer'])->middleware('permission:valuation.view')->whereIn('type', ['opening', 'receipt', 'adjustment'])->whereNumber('layer')->name('layers.show');
        Route::get('/reconciliation', [ValuationController::class, 'reconciliation'])->middleware('permission:valuation.view')->name('reconciliation');
        Route::get('/provisional', [ValuationController::class, 'provisional'])->middleware('permission:valuation.view')->name('provisional');
        Route::post('/layers/{layer}/adjust', [ValuationController::class, 'adjust'])->middleware('permission:valuation.adjust')->whereNumber('layer')->name('adjust');
        Route::get('/periods', [ValuationController::class, 'periods'])->middleware('permission:valuation.periods.manage')->name('periods.index');
        Route::post('/periods', [ValuationController::class, 'storePeriod'])->middleware('permission:valuation.periods.manage')->name('periods.store');
        Route::post('/periods/{period}/close', [ValuationController::class, 'closePeriod'])->middleware('permission:valuation.periods.manage')->whereNumber('period')->name('periods.close');
        Route::post('/periods/{period}/reopen', [ValuationController::class, 'reopenPeriod'])->middleware('permission:administration.periods.reopen')->whereNumber('period')->name('periods.reopen');
    });

// Issue #16: documents, audit and administration (FR-ADM-01 to FR-ADM-07).
Route::middleware(['auth', 'identity.active', 'identity.session'])->group(function () {
    Route::get('/audit', [AuditController::class, 'index'])->middleware('permission:identity.audit.view')->name('audit.index');
    Route::get('/audit/{source}/{event}', [AuditController::class, 'show'])->middleware('permission:identity.audit.view')
        ->where('source', '[a-z_]+_audit_events')->whereNumber('event')->name('audit.show');

    // Attachment access follows the parent record's own permissions, checked in the controller.
    Route::post('/attachments', [AttachmentController::class, 'store'])->name('attachments.store');
    Route::get('/attachments/{attachment}', [AttachmentController::class, 'download'])->whereNumber('attachment')->name('attachments.download');
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('attachments.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/failed-jobs/{uuid}', [NotificationController::class, 'failedJob'])->middleware('permission:administration.jobs.view')
        ->whereUuid('uuid')->name('notifications.failed-jobs.show');
    Route::get('/notifications/posting-conflicts/{conflict}', [NotificationController::class, 'postingConflict'])
        ->middleware('permission:administration.jobs.view')->whereNumber('conflict')->name('notifications.posting-conflicts.show');
    Route::post('/notifications/posting-conflicts/{conflict}/resolve', [NotificationController::class, 'resolvePostingConflict'])
        ->middleware('permission:administration.jobs.view')->whereNumber('conflict')->name('notifications.posting-conflicts.resolve');

    Route::get('/customers', [CustomerHistoryController::class, 'index'])->middleware('permission:parties.view')->name('customers.index');
    Route::get('/customers/{customer}', [CustomerHistoryController::class, 'show'])->middleware('permission:parties.view')
        ->whereNumber('customer')->name('customers.show');

    Route::get('/sales/invoices/{invoice}', [InvoiceDocumentController::class, 'show'])->middleware('permission:sales.view')
        ->whereNumber('invoice')->name('sales.invoices.show');
});
