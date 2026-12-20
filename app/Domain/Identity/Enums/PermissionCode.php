<?php

namespace App\Domain\Identity\Enums;

enum PermissionCode: string
{
    case UsersView = 'identity.users.view';
    case UsersCreate = 'identity.users.create';
    case UsersEdit = 'identity.users.edit';
    case UsersActivate = 'identity.users.activate';
    case UsersDeactivate = 'identity.users.deactivate';

    case RolesAssign = 'identity.roles.assign';
    case ScopesAssign = 'identity.scopes.assign';
    case SessionsRevoke = 'identity.sessions.revoke';
    case AuditView = 'identity.audit.view';

    case OrganizationView = 'organization.view';
    case OrganizationUpdate = 'organization.update';

    case LocationsCreate = 'organization.locations.create';
    case LocationsUpdate = 'organization.locations.update';

    case RegistersCreate = 'organization.registers.create';
    case RegistersUpdate = 'organization.registers.update';

    case StaffAssign = 'organization.staff.assign';

    case TendersCreate = 'organization.tenders.create';
    case TendersUpdate = 'organization.tenders.update';

    case OpeningStockPost = 'inventory.opening_stock.post';
    case OpeningStockPriceEdit = 'inventory.opening_stock.price.edit';

    case SetupSalesView = 'sales.setup.view';
    case SetupSalesPost = 'sales.setup.post';
    case SalesReverse = 'sales.reverse';
    case SalesApprove = 'sales.approve';

    case ReceiptsPrint = 'receipts.print';
    case ReceiptsReprint = 'receipts.reprint';

    case ReportsView = 'reports.view';
    case ReportsExport = 'reports.export';

    case CostsView = 'costs.view';
    case MarginsView = 'margins.view';

    case PricesOverride = 'prices.override';
    case DiscountsApply = 'discounts.apply';
    case CreditSalesPost = 'credit_sales.post';
    case RefundsProcess = 'refunds.process';
    case CashMovementsManage = 'cash_movements.manage';

    case ProtectedDataExport = 'protected_data.export';

    case ApprovalsRequest = 'approvals.request';
    case ApprovalsDecide = 'approvals.decide';

    case CatalogueView = 'catalogue.view';
    case CatalogueItemsCreate = 'catalogue.items.create';
    case CatalogueItemsUpdate = 'catalogue.items.update';
    case CatalogueItemsDeactivate = 'catalogue.items.deactivate';
    case CatalogueCategoriesManage = 'catalogue.categories.manage';
    case CatalogueReferenceDataManage = 'catalogue.reference_data.manage';
    case CataloguePurchasePricesView = 'catalogue.purchase_prices.view';
    case CatalogueSettingsManage = 'catalogue.settings.manage';
    case CatalogueStickersPrint = 'catalogue.stickers.print';

    case PricingView = 'pricing.view';
    case PricingPriceListsManage = 'pricing.price_lists.manage';
    case PricingTaxesManage = 'pricing.taxes.manage';
    case PricingChargesManage = 'pricing.charges.manage';
    case PricingTaxExemptionsApply = 'pricing.tax_exemptions.apply';
    case ChargesApply = 'charges.apply';

    case PartiesView = 'parties.view';
    case PartiesCustomersManage = 'parties.customers.manage';
    case PartiesSuppliersManage = 'parties.suppliers.manage';
    case PartiesDuplicatesReview = 'parties.duplicates.review';
    case PartiesCreditView = 'parties.credit.view';
    case PartiesCreditManage = 'parties.credit.manage';
    case PartiesStatementsView = 'parties.statements.view';

    case PurchasingView = 'purchasing.view';
    case PurchaseOrdersCreate = 'purchasing.orders.create';
    case PurchaseOrdersUpdate = 'purchasing.orders.update';
    case PurchaseOrdersIssue = 'purchasing.orders.issue';
    case PurchaseOrdersCancel = 'purchasing.orders.cancel';
    case GoodsReceiptsCreate = 'purchasing.receipts.create';
    case GoodsReceiptsStandaloneCreate = 'purchasing.receipts.standalone.create';
    case GoodsReceiptsPost = 'purchasing.receipts.post';
    case GoodsReceiptsOverageApprove = 'purchasing.receipts.overage.approve';
    case GoodsReceiptsReverse = 'purchasing.receipts.reverse';
    case PurchasingAttachmentsManage = 'purchasing.attachments.manage';

    case BillingView = 'billing.view';
    case SupplierBillsCreate = 'billing.bills.create';
    case SupplierBillsResolve = 'billing.bills.resolve';
    case SupplierBillsPost = 'billing.bills.post';
    case SupplierPaymentsCreate = 'billing.payments.create';
    case SupplierReturnsCreate = 'billing.returns.create';
    case SupplierReturnsDispatch = 'billing.returns.dispatch';
    case VendorCreditsCreate = 'billing.credits.create';
    case VendorCreditsApply = 'billing.credits.apply';
    case SupplierSettlementsReverse = 'billing.settlements.reverse';
    case BillingAttachmentsManage = 'billing.attachments.manage';

    case PosView = 'pos.view';
    case PosCartManage = 'pos.cart.manage';
    case PosComplete = 'pos.complete';
    case PosCustomersRegister = 'pos.customers.register';

    case SalesView = 'sales.view';
    case SalesOrdersManage = 'sales.orders.manage';
    case SalesInvoicesPost = 'sales.invoices.post';
    case SalesInvoicesVoid = 'sales.invoices.void';
    case SalesDispatchPost = 'sales.dispatch.post';

    case PaymentsView = 'payments.view';
    case CustomerPaymentsCreate = 'payments.customer.create';
    case CustomerPaymentsAllocate = 'payments.customer.allocate';
    case CustomerPaymentsReverse = 'payments.customer.reverse';

    case ReturnsView = 'returns.view';
    case ReturnsManage = 'returns.manage';
    case ReturnsApprove = 'returns.approve';
    case ReturnsReceive = 'returns.receive';
    case CreditsPost = 'returns.credits.post';

    case SessionsView = 'sessions.view';
    case SessionsOpen = 'sessions.open';
    case SessionsClose = 'sessions.close';
    case SessionsReconcile = 'sessions.reconcile';

    case InventoryView = 'inventory.view';
    case InventoryCountsManage = 'inventory.counts.manage';
    case InventoryAdjustmentsPost = 'inventory.adjustments.post';
    case InventoryConditionsMove = 'inventory.conditions.move';

    case ValuationView = 'valuation.view';
    case ValuationAdjust = 'valuation.adjust';
    case ValuationPeriodsManage = 'valuation.periods.manage';

    case PeriodsReopen = 'administration.periods.reopen';
    case JobsView = 'administration.jobs.view';
}
