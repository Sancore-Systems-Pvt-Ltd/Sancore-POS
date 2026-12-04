# Supplier bills, payments, returns and credits baseline (BIL / AT-07 and AT-08)

## Implementation status — 2026-12-03

Issue #7 is implemented as a Billing domain in the Laravel modular monolith. Billing owns supplier bills, bill-to-order/receipt matching, duplicate and mismatch resolution, supplier payments and advances, supplier returns, vendor credits/refunds, linked corrections, and billing audit evidence.

The exact external AT-07, AT-08, and BR-01–BR-18 text is not stored in this repository. Staging sign-off must copy and execute the authoritative material; automated coverage does not by itself mark external acceptance passed.

## Boundary decisions

- Purchasing owns purchase orders and immutable goods receipts. Billing references those records for three-way matching.
- Posting a supplier bill creates a supplier-payable ledger credit and never creates inventory movements or cost layers.
- Duplicate invoice numbers are detected per supplier after whitespace/case normalization. A separately authorized resolution with a reason is required before posting.
- Item bill lines can reference purchase-order and posted goods-receipt lines. Quantity or unit-rate variance is persisted and must be resolved before posting.
- Expense lines require an expense account and do not require an inventory identity.
- Supplier payments create debit ledger entries. The allocated part and unallocated advance are recorded separately, preventing an advance from being reused beyond its remaining amount.
- Supplier returns create negative inventory movements only when dispatched. A vendor credit remains a separate financial document that may reference the dispatched return.
- Vendor-credit applications and refunds share the credit's locked ledger balance, preventing double use.
- Payment and credit reversals retain the original entries, mark linked allocations reversed, and post a linked correction entry. Confirmed refunds block credit reversal until a refund correction workflow is completed.
- Money uses integer minor units. Quantities use `decimal(18, 6)` and cross the API as strings.
- Supporting bill files are private and available only through an authorized download endpoint.

## Requirement traceability

| Requirement | Implementation | Primary verification |
| --- | --- | --- |
| FR-BIL-01 | `supplier_bills`, item/expense lines, dates, tax, adjustments, notes and private attachments | bill create/post tests and authorized routes |
| FR-BIL-02 | supplier-scoped normalized duplicate detection plus authorized reasoned resolution | duplicate negative/positive test |
| FR-BIL-03 | purchase-order/receipt references with persisted quantity/rate match evidence | mismatch negative/positive test |
| FR-BIL-04 | payable ledger posting; Billing never calls receipt stock posting | payable created and stock count unchanged test |
| FR-BIL-05 | method, account, date, reference and many-bill payment allocations | multi-allocation payment test |
| FR-BIL-06 | separate payment and advance ledger entries with locked remaining checks | advance persistence and allocation guard tests |
| FR-BIL-07 | dispatched return stock movement and separately recorded vendor credit | return/credit separation test |
| FR-BIL-08 | vendor-credit bill use or confirmed refund through one remaining-balance source | double-use negative test and refund test |
| FR-BIL-09 | linked correction document, reversed allocations and recalculated statement data | payment reversal/reopened bill test |

## API workflow

1. `POST /billing/bills` records a draft bill and its match evidence.
2. `POST /billing/bills/{bill}/resolve` records an authorized duplicate or mismatch decision.
3. `POST /billing/bills/{bill}/post` creates the payable without stock.
4. `POST /billing/payments` records allocations and any remaining advance.
5. `POST /billing/payments/{payment}/allocate-advance` applies retained advance value to a later bill.
6. `POST /billing/returns`, then `POST /billing/returns/{return}/dispatch`, records actual goods sent back.
7. `POST /billing/credits` records the supplier's financial credit separately.
8. `POST /billing/credits/{credit}/apply` or `/refund` consumes the remaining credit once.
9. `POST /billing/settlements/{payment|credit}/{id}/reverse` posts a linked correction.

## Automated evidence

Run on 2026-12-03 in the isolated MariaDB test database:

| Suite | Result |
| --- | --- |
| Billing feature suite | 6 passed, 61 assertions |
| Full application suite | 62 passed, 538 assertions |

## Staging evidence

| Field | Recorded value |
| --- | --- |
| Staging URL | |
| Deployed commit/version | |
| Database engine/version | |
| Test data/reference | |
| Tester | |
| Test date (Asia/Colombo) | |

| Scenario | Expected | Actual | Result | Evidence |
| --- | --- | --- | --- | --- |
| AT-07 | Copy exact RS expected outcome | | Pass/Fail | |
| AT-08 | Copy exact RS expected outcome | | Pass/Fail | |
| Duplicate invoice | Posting blocked until authorized resolution | | | |
| Quantity or price mismatch | Posting blocked until authorized resolution | | | |
| Bill posting | Payable created; receipt stock unchanged | | | |
| Multi-bill payment | Allocations and advance remain exact | | | |
| Supplier return | Actual dispatched stock recorded separately from credit | | | |
| Vendor credit/refund | Remaining value cannot be reused | | | |
| Linked correction | Original retained and bill balance recalculated | | | |

Add one row per applicable BR-01–BR-18 rule using the exact authoritative wording and attach cross-module evidence.
