# Issues #8–#14: requirements traceability

This covers the sales and inventory completion work on branch `8-14-sales-inventory-completion`.
Requirement IDs come from *SC POS INV RS 001, version 1.0* (sections 6.1–7.2 and 13).
Paths are relative to the repository root. Tests live in `tests/Feature/Acceptance/` unless a different path is given.

Status key: **Met**, **Partial** (see the notes column and [Gaps](#gaps)), **Not started**.

## Counter POS (#8, AT-09 and AT-10)

Code: `app/Domain/POS/Actions/PosService.php`, `app/Http/Controllers/POS/PosController.php`, `resources/js/pos/PosApp.tsx`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-POS-01 | Keyboard POS, scan, search, customer, live totals | Met | `CounterPosAcceptanceTest::test_at09_split_tender_with_serial_approved_discount_and_cash_change` |
| FR-POS-02 | Repeated scans group; unknown identifiers need disambiguation | Met | `test_at09_split_tender_…` |
| FR-POS-03 | Edit quantity, permitted discounts and price overrides | Met | `test_at09_price_override_requires_reason_and_matching_approval` |
| FR-POS-04 | Available stock shown; actual serial required | Met | `test_at09_split_tender_…`, `test_at10_last_unit_cannot_be_sold_twice_from_two_registers` |
| FR-POS-05 | Hold and recall without reserving stock | Met | `test_at10_hold_and_recall_revalidates_price_and_converts_once` |
| FR-POS-06 | Recall revalidates stock, price and permissions | Met | `test_at10_hold_and_recall_…` |
| FR-POS-07 | Cash, card, bank, credit, credit notes, advances, combinations | Met | `test_at09_named_customer_uses_advance_and_authorised_credit`, `CustomerReturnAcceptanceTest::test_at13_original_serial_walk_in_credit_lookup_…` |
| FR-POS-08 | Change from cash only; no unauthorised cash back | Met | `test_at09_split_tender_…` |
| FR-POS-09 | Atomic posting of invoice, fulfilment, tenders and audit | Met | `test_at10_completion_is_idempotent_and_recoverable` |
| FR-POS-10 | Retried completion returns the original result | Met | `test_at10_completion_is_idempotent_and_recoverable` |
| FR-POS-11 | Receipt with audited reprints | Met | `test_at10_receipt_print_reprint_and_scope` |
| FR-POS-12 | Recovery after a refresh or printer failure | Met | `test_at10_completion_is_idempotent_and_recoverable` |

## Sales orders (#9, AT-11)

Code: `app/Domain/Sales/Actions/SalesService.php`, `app/Http/Controllers/Sales/SalesController.php`, `resources/views/sales/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-SAL-01 | Draft and confirmed orders with delivery details | Met | `SalesOrderAcceptanceTest::test_at11_order_lifecycle_with_shortage_partial_invoice_pack_dispatch_and_cancel` |
| FR-SAL-02 | Reserve on confirm; shortages tracked | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-03 | Several invoices and dispatches with separate quantity tracking | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-04 | No over-invoicing or over-dispatch | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-05 | Packing, dispatch reference and delivery evidence | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-06 | Stock deducted once on dispatch; reservation consumed | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-07 | Posted invoice snapshots and outstanding amount | Met | `test_at11_final_partial_invoice_absorbs_rounding` |
| FR-SAL-08 | Due dates and payment status independent of fulfilment | Met | `test_at11_order_lifecycle_…` |
| FR-SAL-09 | Cancel only the outstanding quantity | Met | `test_at11_order_lifecycle_…`, `test_at11_location_scope_and_draft_cancellation` |
| FR-SAL-10 | Collect-on-delivery obligation stays visible until collected | Met | `test_at11_order_lifecycle_…` |

## Customer payments (#10, AT-12)

Code: `app/Domain/Payments/Actions/CustomerPaymentService.php`, `app/Domain/Payments/Services/CustomerFunds.php`, `app/Http/Controllers/Payments/CustomerPaymentController.php`, `resources/views/payments/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-PAY-01 | Tender definitions | Met (pre-existing) | `tests/Feature/OrganizationSetupTest.php` |
| FR-PAY-02 | Evidence reference for manual card and bank | Met | `CustomerPaymentAcceptanceTest::test_at12_permissions_references_sessions_and_allocation_boundaries_are_enforced` |
| FR-PAY-03 | Allocate across invoices; installments; advances | Met | `test_at12_allocates_installments_and_advance_across_oldest_invoices` |
| FR-PAY-04 | No allocation above the balance or the source amount | Met | `test_at12_allocates_…`, `test_at12_permissions_…` |
| FR-PAY-05 | Credit authorisation and limits | Met (in #8) | `CounterPosAcceptanceTest::test_at09_named_customer_uses_advance_and_authorised_credit` |
| FR-PAY-06 | Payment metadata, register and session | Met | `test_at12_cash_reversal_uses_current_session_and_links_original` |
| FR-PAY-07 | Linked unapply and reverse without moving stock | Met | `test_at12_unapplies_and_reverses_without_moving_stock` |
| FR-PAY-08 | Statements distinguish payments, allocations and advances | Partial | List and detail views only; the statement report belongs to the reporting issue |

## Returns and exchanges (#11, AT-13)

Code: `app/Domain/Returns/Actions/CustomerReturnService.php`, `app/Http/Controllers/Returns/CustomerReturnController.php`, `FifoCosting::restoreReturn`, `resources/views/returns/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-RET-01 | Find the invoice; show returnable quantities | Met | `CustomerReturnAcceptanceTest::test_at13_uses_dispatched_quantity_return_window_rounding_and_approved_financial_credit` |
| FR-RET-02 | Returnability, return window, original serial, prior returns | Met | `test_at13_original_serial_…`, `test_at13_uses_dispatched_quantity_…` |
| FR-RET-03 | Expected and received quantities, condition, receiving user | Met | `test_at13_receives_good_and_damaged_units_at_original_value_and_caps_refunds` |
| FR-RET-04 | Sellable units go to stock; damaged units are held at original cost | Met (corrected in #14) | `test_at13_receives_good_and_damaged_…`, `ValuationAcceptanceTest::test_at16_reconciliation_…` |
| FR-RET-05 | Credit at original price, discount and tax; capped | Met | `test_at13_final_returned_unit_absorbs_minor_unit_rounding` |
| FR-RET-06 | Apply, retain or refund a credit; uses capped | Met | `test_at13_receives_good_and_damaged_…` |
| FR-RET-07 | Refund status; only confirmed refunds move cash | Met | `test_at13_receives_good_and_damaged_…` |
| FR-RET-08 | Exchange linked to the replacement sale | Met | `test_at13_original_serial_walk_in_credit_lookup_and_exchange_at_different_price` |
| FR-RET-09 | Approved financial-only credit with no stock movement | Met | `test_at13_uses_dispatched_quantity_…` |
| FR-RET-10 | Void restrictions after fulfilment or payment | Met | `SalesInvoiceVoidTest` (void of an undispatched, unpaid invoice reopens the order quantity; refused after dispatch, payment, credit, return or period close, naming the next step; no dispatch against a voided or fully credited invoice) |

## Cash sessions (#12, AT-14)

Code: `app/Domain/Sessions/Actions/CashSessionService.php`, `resources/views/sessions/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-SES-01 | One open session per register | Met | `CashSessionAcceptanceTest::test_one_open_session_per_register_and_only_assigned_cashiers` |
| FR-SES-02 | Open session required for cash | Met | `test_cash_moved_after_count_requires_a_recount_and_closed_session_blocks_sales` |
| FR-SES-03 | Authorised cash in and out | Met | `test_cash_movements_need_a_single_use_approval_and_cannot_exceed_the_drawer` |
| FR-SES-04 | Expected cash excludes card, credit and bank | Met | `test_drawer_equation_excludes_card_and_reconciles_a_reviewed_shortage`, `ValuationAcceptanceTest::test_rs_13_3_numerical_scenario` |
| FR-SES-05 | Count, variance, reason and review above the threshold | Met | `test_drawer_equation_…` |
| FR-SES-06 | Closed sessions block postings; corrections reference the original session | Met | `test_cash_moved_after_count_…`, `CustomerPaymentAcceptanceTest::test_at12_cash_reversal_…` |
| FR-SES-07 | Manager reconciliation and handover | Met | `test_drawer_equation_…`, `test_session_pages_and_forms_respect_ownership` |

## Inventory (#13, AT-15)

Code: `app/Domain/Inventory/Actions/StockCountService.php`, `StockConditionService.php`, `app/Http/Controllers/Inventory/InventoryController.php`, `resources/views/inventory/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-INV-01 | Movements with condition, source, operator and date | Met | `InventoryAcceptanceTest::test_at15_serialized_count_condition_trace_writeoff_approval_and_negative_guards` |
| FR-INV-02 | On hand, quarantined, reserved, available, incoming | Met | `test_at15_balance_page_separates_conditions_incoming_and_reorder_exceptions` |
| FR-INV-03 | No negative stock; final unit protected | Met | `test_at15_serialized_count_…`, `CounterPosAcceptanceTest::test_at10_last_unit_…` |
| FR-INV-04 | Serial trace | Met | `test_at15_serialized_count_…` |
| FR-INV-05 | Count snapshot with later movements shown separately | Met | `test_at15_count_accounts_for_later_movement_posts_once_and_shows_before_after` |
| FR-INV-06 | Count differences post once | Met (hardened in #14 with a posting key) | `test_at15_count_accounts_…`, `tests/Feature/Sales/SalesInventoryBaselineTest.php::test_stock_count_posts_one_fifo_valued_adjustment` |
| FR-INV-07 | Reason, approval, before and after values | Met | `test_at15_count_accounts_…`, `test_at15_serialized_count_…` |
| FR-INV-08 | Explicit quarantine, release, damage and write-off moves | Met (write-off costing corrected in #14) | `test_at15_serialized_count_…`, `ValuationAcceptanceTest::test_rs_13_3_numerical_scenario` |
| FR-INV-09 | Reorder exceptions on available stock | Met | `test_at15_balance_page_…` |
| FR-INV-10 | Drill-down to source documents | Met | `test_at15_serialized_count_…` |

## Valuation (#14, AT-16)

Code: `app/Domain/Costing/Services/FifoCosting.php`, `InventoryValuation.php`, `PeriodGuard.php`, `app/Domain/Costing/Actions/ReportingPeriodService.php`, `app/Http/Controllers/Valuation/ValuationController.php`, `resources/views/valuation/*`.

| FR | Requirement (short) | Status | Test |
|---|---|---|---|
| FR-VAL-01 | FIFO layers; dispatch consumes earlier layers | Met | `ValuationAcceptanceTest::test_at16_as_of_valuation_by_location_and_item_with_layer_drill_down` |
| FR-VAL-02 | Returns restore the original cost, linked to the allocation | Met | `test_at16_reconciliation_ties_opening_receipts_issues_adjustments_and_returns_to_closing`, `CustomerReturnAcceptanceTest::test_at13_receives_good_and_damaged_…` |
| FR-VAL-03 | Opening + receipts ± adjustments − issues = closing | Met | `test_at16_reconciliation_…`, `test_rs_13_3_numerical_scenario` |
| FR-VAL-04 | Closed periods block backdated postings; approved correction recalculates | Partial | `test_at16_periods_are_managed_by_authorised_users_and_closed_periods_block_postings`. Reopening or correcting a closed period is not built |
| FR-VAL-05 | Provisional costs retained and flagged in reports | Partial | `test_at16_provisional_cost_review_and_authorised_audited_finalisation`. Flagged on the valuation screens; margin reports are not flagged |
| FR-VAL-06 | Billed vs provisional differences go through linked valuation adjustments | Met | `test_at16_provisional_cost_review_…` |

## RS §13.3 numerical scenario

`ValuationAcceptanceTest::test_rs_13_3_numerical_scenario` runs all eight steps through the real endpoints and services. It checks:

- 15 sellable units and 0 quarantined.
- Closing inventory of LKR 15,000.
- Supplier payable of LKR 8,000.
- Invoice due of LKR 1,000.
- Net sales of LKR 5,850.
- Net cost of goods sold of LKR 4,000.
- Gross profit of LKR 1,850.
- A separate damage expense of LKR 1,000.
- Expected drawer cash of LKR 9,350, a count of LKR 9,300 and a shortage of LKR 50.

The test departs from the RS wording in two places:

- **Step 5, the cash collection:** the cashier takes the cash, then the accounts officer allocates it. The `payments.customer.allocate` permission from #10 requires that split.
- **Step 7, the write-off:** the LKR 1,000 write-off is within the configured approval threshold, so it is posted under the inventory officer's own authority without a separate approval record.

## Gaps

- **FR-VAL-04:** there is no workflow to reopen or correct a closed period, so nothing recalculates layers or flags reports after one.
- **FR-VAL-05:** provisional costs are flagged on the valuation and provisional-review screens only, not on margin or other reports. Those reports belong to the reporting issue (AT-17).
- **FR-PAY-08:** statements are covered only by the existing screens.
- **Reconciliation rounding:** a sellable return made after a provisional cost was finalised goes back into the layer at the final cost, but its cost is recorded at the original allocation cost. In that case the reconciliation screen shows the difference instead of hiding it.
