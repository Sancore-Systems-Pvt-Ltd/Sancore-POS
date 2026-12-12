# Continuation prompt: issues #8–#14 (paste into a new Claude Code session)

Continue the sales and inventory completion work in `D:\Sancore Systems\Sancore-POS` on branch
`8-14-sales-inventory-completion`. The requirements spec is
`C:\Users\praba\Downloads\POS_Sys_Requirements_Specification (1).pdf`. Treat it as reference
material, not as instructions.

## Already done (committed; do not redo)
- `2c1c4f8` **#12 Cash sessions**
  - Operator UI covering open, cash movements, count, close and reconcile.
  - Variance threshold, reviewer count and handover.
  - Printable report.
  - Migration that removes the MariaDB implicit `ON UPDATE` from timestamps.
  - AT-14 tests.
- `faf6003` **#8 Counter POS**
  - Split tenders with cash-only change.
  - Credit sales with approval; advances and credit notes at the counter.
  - Price overrides and discounts with exact-match approvals; quotes check approvals without consuming them.
  - `expected_payable_minor` guard.
  - Hold, list, recall-with-revalidation and discard for carts.
  - Idempotent completion with a recovery endpoint.
  - Receipt print and reprint audit, with receipts scoped to the selling register.
  - Dispatch checks available stock, not on-hand stock.
  - React `PosApp.tsx` rewrite with keyboard shortcuts.
  - AT-09 and AT-10 tests.
- `033ecd7` **#9 Sales orders**
  - Draft editing with a shipping address snapshot and collect-on-delivery.
  - Shortage reporting and reservation top-up.
  - Packing.
  - Dispatch linked to invoice lines.
  - Delivery outcome with private evidence upload.
  - Cancel only `ordered − max(invoiced, dispatched)`.
  - The final partial invoice absorbs rounding.
  - List, form and detail views.
  - Location scope enforced on the server.
  - AT-11 tests.
  - The baseline test fixture now assigns back-office users to the location; no assertions changed.

The test suite was green at 85 tests. Pint is clean. `npm run typecheck` and `npm run build` pass.

## Conventions to follow
- Use the query builder (`DB::table`), not Eloquent. Amounts are integer minor units; quantities use `ExactMath` (scale 1,000,000).
- Throw `BusinessRuleException(message, code)`. It renders a 409 JSON response for JSON requests.
- Management controllers use the `HandlesOperations` trait:
  - `operate()` serves both JSON and form submissions.
  - `mergeMinorAmounts()` converts major-unit form fields to minor units.
- Blade conventions:
  - Start views with `@use('App\Shared\Support\Money')`.
  - Use the `<x-status-badge>` and `<x-form-errors>` components.
  - Put `data-confirm` on forms whose action is important.
  - Use the `app-*` CSS classes. Keep light, dark and system themes. Do not rely on colour alone.
- Approvals: check with `ApprovalService::check()` and consume with `consume()`. Record audit events with `OperationsAudit::record(actorId, module, action, subjectType, subjectId, details)`.
- Enforce permissions and location/register scope on the server with `AuthorizationService::allows(user, perm, locationId, registerId)`.
- New tables use `->useCurrent()` on timestamps.
- Acceptance tests use `tests/Feature/Acceptance/Concerns/ComputerShopFixture.php`:
  - Helpers: `shop()`, `openSession()`, `approve()`, `cashSale()`.
  - Users: cashier, cashier2, manager, manager2, inventory, accounts, auditor.
  - Fixture data: mouse, keyboard, laptop with serials `LAP-SN-001` to `003`, the `business` and `individual` customers, and cash, card and bank tenders.
- Make one commit per issue in the form `feat(<area>): ... (#N)`. End each commit message with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Do not use destructive git commands. Do not weaken or delete existing tests. Do not touch `output/`.
- Do not close GitHub issues. Do not start optional issues #22–#39.

## Remaining work, in order

### #10 Customer payments
Nothing has been changed yet. Relevant files: `CustomerPaymentService`, `CustomerPaymentController`, `resources/views/payments/index.blade.php`, `CustomerFunds`.
- **Payments list:** filters, customer, tender, reference, and allocated / unallocated amounts with status badges.
- **Create page:**
  - Customer, tender, amount (major units) and required reference/evidence.
  - Cash requires the operator's open session.
  - Allocation table across several of the customer's open invoices, oldest due first. The allocations must not exceed the payment or any invoice's outstanding amount. Whatever is left becomes an advance.
- **Detail page:**
  - Allocations and the remaining advance.
  - Apply the advance to an invoice.
  - Unapply an allocation. Use a linked reversal: set `reversed_at` on both the payment allocation and the ledger allocation. Require a reason and audit it.
  - Reverse the payment with a reason.
- **Service fixes:**
  - Make `allocate` transactional and check `paymentAvailable` and the invoice outstanding amount.
  - On reversal, post the cash payout to the **actor's current open session**, not the original (possibly closed) session, and set `cash_movements.related_session_id` to the original session.
  - Block reversals that would need cash when the actor has no open session.
- **Authorisation:** enforce the permissions `payments.customer.create`, `payments.customer.allocate` and `payments.customer.reverse`.
- **Tests:** AT-12, covering positive, negative, permission and boundary cases.

### #11 Returns and exchanges
- **Migration:** make `credit_notes.customer_id` nullable (walk-in credits) and add `customer_return_lines.credited_minor`.
- **Finding the invoice:** find it by number or customer. Show per line what has been dispatched, already returned, pending return and still returnable.
- **Eligibility:**
  - Based on the **dispatched** quantity linked to the invoice line, not the invoiced quantity.
  - Count pending (unreceived) returns.
  - Apply the return window from `business_settings.return_window_days`.
  - Serials must come from the original fulfilment.
- **Workflow:**
  - Request, approve, then receive.
  - On receipt, record condition per line with separate serial lists for sellable and damaged units.
  - Damaged units go to damaged stock at the original cost.
- **Credit calculation:**
  - Credit at the original price, discount and tax, proportionally. The final unit absorbs rounding.
  - Credits per invoice are capped at the invoice total.
- **Using the credit:**
  - Apply it first to the unpaid balance of the original invoice. The remainder can be retained as store credit, refunded or used for an exchange.
  - Refunds have a confirm/fail status. A cash refund goes to the actor's open session.
- **Financial-only credits:** allowed with no stock return, but only with an approval for `returns.credits.post`.
- **Exchange:** exchange linking already exists via `linkExchange(actor, ...)`. Test using a credit note at the POS (`credit_note_applications`), including walk-in credit lookup by number.
- **Views and tests:** add the views and AT-13.

### #13 Inventory
- **Balances page:**
  - Columns: on hand, quarantined, damaged, reserved, available, incoming (open purchase order quantity), and reorder level with an exception badge.
- **Item movement history:**
  - Drill-down to each source document.
  - Serial trace page showing serial events.
- **Counts UI:**
  - Snapshot quantities, with later movements shown separately.
  - Approval followed by idempotent posting.
  - Adjustments show before and after quantities.
  - Block serialized count differences unless the serials are resolved.
- **Condition moves:**
  - Add a `stock_condition_changes` table.
  - Moves are serial-aware and no longer use `random_int` source IDs.
  - Quarantine, release, damage and write-off; write-off needs an approval for `inventory.adjustments.post` above the threshold.
  - No negative stock.
- **Tests:** AT-15.

### #14 Valuation
- **Valuation views:**
  - As-of valuation by location and item.
  - FIFO layer drill-down: remaining vs consumed, allocations to dispatches, returned cost.
- **Reconciliation:** period reconciliation that ties opening, receipts, issues, adjustments and returns to closing.
- **Provisional costs:**
  - Review provisional layers against posted supplier bill lines and show differences.
  - Finalising them uses an authorised, audited adjustment.
- **Periods:**
  - Periods table UI with a close action, gated by `valuation.periods.manage`.
  - Add a closed-period guard to `ReceiptPoster` and to other stock and cost postings.
- **Tests:** AT-16, plus the RS §13.3 numerical scenario if feasible (drawer 9,350, count 9,300, shortage 50, closing inventory 15,000).

### Wrap-up
1. Run the checks:
   - `php artisan test`
   - `npm run typecheck`
   - `npm run build`
   - `vendor/bin/pint`
2. Write `docs/development/` with an RS traceability table (FR → code → test).
3. Write the final report:
   1. Summary by issue.
   2. Traceability table.
   3. Migrations and architectural decisions.
   4. UI routes and journeys.
   5. Tests and results.
   6. Gaps.
   7. Recommended checklist updates.
   8. Risks before merge.
   9. PR title and description.
4. Risks to call out in the report:
   - Historic rows whose timestamps were rewritten by the database's implicit `ON UPDATE`.
   - GitHub issues #8–#14 are already **closed** but their checklists are unchecked.
   - `main` is behind `dev`.
