# Reporting traceability against RS section 12

The RS lists 23 baseline report families (Section 12) plus `FR-REP-01` through `FR-REP-06` and `AT-17`.
Implementation evidence is in `app/Http/Controllers/Reporting/`, `resources/views/reporting/`, `app/Http/Middleware/ReportMetadata.php`, `DashboardController.php`, and `tests/Feature/Acceptance/ReportingAcceptanceTest.php`.

## Baseline requirements (`FR-REP-01`–`FR-REP-06`)

| ID | Requirement (short) | Status | Where | Test |
|---|---|---|---|---|
| FR-REP-01 | Dashboard KPIs use the same underlying ledgers | Met | `DashboardController`, `dashboard/index.blade.php` | `test_at17_historical_as_of_balances_and_dashboard_agree_with_ledgers` |
| FR-REP-02 | Section 12 reports with date, location, item, party, register, operator filters | Met | `ReportRegistry`, `ReportViewController`, 14 Reporting controllers | `test_report_catalogue_and_all_report_families_render_for_administrator` |
| FR-REP-03 | Display basis, cutoff, filters, currency, generated time | Met | `ReportMetadata`, `reporting/show.blade.php`, `PrintReportController` | `test_report_catalogue_and_all_report_families_render_for_administrator` |
| FR-REP-04 | Authorized CSV export and printable PDF/HTML with audit | Met | `ReportExportController`, `PrintReportController`, `SalesReportController` | `test_sales_summary_matches_posted_invoices_and_export_is_audited` |
| FR-REP-05 | Drill-down to documents; draft/posted/reversed/provisional visibility | Met | `document_url` links, `GrossProfitController`, `reporting/show.blade.php` | `test_at17_provisional_costs_are_flagged_on_margin_and_valuation_reports` |
| FR-REP-06 | Historical as-of balances calculated from effective events | Met | `PartyStatement`, `InvoiceRegisterController`, `InventoryValuation` | `test_at17_historical_as_of_balances_and_dashboard_agree_with_ledgers` |

## Section 12 report catalogue

| Report family | Slug / Route | Status | Notes |
|---|---|---|---|
| Sales summary | `sales` (`/reports/sales`, `/reports/view/sales`) | Met | Invoice revenue, credits, net sales, tax, discounts, charges, rounding |
| Sales analysis | `sales-analysis` (`/reports/analysis/sales`) | Met | Net sales and quantity by item, category, party, operator, register |
| Invoice register | `invoices` (`/reports/invoices`) | Met | Status, due date, payment/credit allocations, fulfillment count, balance |
| Customer balances and aging | `customer-aging` (`/reports/aging/customer`) | Met | Historical as-of ledger balance, unused credits, due-date aging buckets |
| Customer collections | `collections` (`/reports/finance/collections`) | Met | Recorded receipts, allocations, remaining advances, location scoped |
| Returns, credits and refunds | `returns` (`/reports/register/returns`) | Met | Source returns, status, drill-down to return record |
| Order fulfillment | `orders` (`/reports/register/orders`) | Met | Sales orders, status, drill-down to order lifecycle |
| Stock summary | `stock` (`/reports/stock`) | Met | Sellable, quarantined, damaged, reserved, available, incoming PO qty |
| Stock movement | `stock-movements` (`/reports/register/stock-movements`, `/reports/stock-movement`) | Met | Dated movements, opening/closing balance (for item/location endpoint), drill-down |
| Reorder and inventory aging | `reorder-aging` (`/reports/reorder-aging`) | Met | Remaining FIFO layer receipt age, reorder thresholds, provisional flags |
| Serial trace | `serials` (`/reports/register/serials`) | Met | Serial lifecycle events with drill-down to holding trace |
| Stock counts and adjustments | `stock-counts` (`/reports/register/stock-counts`) | Met | Count snapshots and status with drill-down |
| FIFO valuation | `inventory` (`/reports/inventory`) | Met | Remaining FIFO value as of date, provisional & period-reopen flags |
| Gross profit by item | `gross-profit` (`/reports/gross-profit`) | Met | Ex-tax net revenue less FIFO cost & returns; flags provisional & unfulfilled lines |
| Purchase order status | `purchase-orders` (`/reports/register/purchase-orders`) | Met | Issued, partial, received, cancelled PO register |
| Purchase analysis | `purchase-analysis` (`/reports/analysis/purchases`) | Met | Receipt quantities and acquisition costs distinct from bill totals |
| Supplier bill register | `supplier-bills` (`/reports/finance/supplier-bills`) | Met | Bills, allocations, remaining payable |
| Supplier balances and aging | `supplier-aging` (`/reports/aging/supplier`) | Met | Historical as-of payable balance, unused credits, aging buckets |
| Supplier payments and credits | `supplier-payments` (`/reports/finance/supplier-payments`) | Met | Outgoing payments, allocations, unapplied advances |
| Cash session closing | `cash-sessions` (`/reports/register/cash-sessions`) | Met | Opening, expected, counted, variance with session report drill-down |
| Tender reconciliation | `tenders` (`/reports/tender-reconciliation`) | Met | Confirmed receipts less refunds by tender and account with references |
| Activity and approvals | `activity` (`/reports/register/activity`) | Met | Operations audit events gated by `identity.audit.view` |
| Import and recovery jobs | `import-jobs` (`/reports/import-jobs`) | Met | Committed batches, per-row status, and recovery verifications |

## Remaining cross-issue note

- **NFR-03 (background exports):** `async=1` queues report and portable CSV exports into private storage with per-user status and download links; see [performance acceptance](performance-acceptance.md). Capacity timings remain to be measured under `#18` `[QA-PERF]`.
- **FR-DAT-05:** Portable CSV exports at `/data/export/{dataset}` are tested for audit and streaming; documented portable schemas and round-trip import verification belong to `#17` `[DAT]`.
