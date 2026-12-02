# Purchase orders and receiving baseline (PUR / AT-06 and AT-07)

## Implementation status — 2026-12-03

Issue #6 is being implemented as a Purchasing domain for the Laravel modular monolith. Purchasing owns purchase orders, goods receipts, tolerance approvals, receipt classifications, standalone receipts, and linked reversals. Inventory owns stock movements and serial holdings. Costing owns provisional receipt-cost layers.

The exact external AT-06, AT-07, and BR-01–BR-18 text is not stored in this repository. Staging sign-off must copy and execute the authoritative material; automated coverage does not by itself mark external acceptance passed.

## Boundary decisions

- Purchase orders reference active supplier, destination location, and catalogue variant identities.
- Draft orders are editable. Issued orders are immutable except for receiving and explicit cancellation of outstanding quantities.
- Receipt classification separates sellable, quarantined, damaged, rejected, and shortage quantities.
- Rejected and shortage quantities do not satisfy the ordered quantity. Sellable, quarantined, and damaged quantities do.
- A standalone receipt requires an active supplier, destination, reason, item costs, and the same validation/posting path as an order-linked receipt.
- Inventory movements and cost layers use database-backed source keys so retries cannot post a receipt twice.
- Posted receipts are never edited or deleted. Reversal creates linked compensating inventory and cost records after dependency checks.
- Serial values are normalized as strings, retain leading zeroes, and may have only one active holding for a variant.
- Money uses integer minor units. Quantities use `decimal(18, 6)` and cross the API as strings.

## Requirement traceability

| Requirement | Planned implementation | Primary verification |
| --- | --- | --- |
| FR-PUR-01 | purchase order header, lines, financial snapshots, notes and private attachments | create/reload tests and UI journey |
| FR-PUR-02 | draft/issue/cancel lifecycle and line quantity projection | immutable issue, partial receipt and cancellation tests |
| FR-PUR-03 | one or more order-linked goods receipts | multiple receipt and outstanding quantity tests |
| FR-PUR-04 | tolerance service and manager approval record | negative, approval and concurrency tests |
| FR-PUR-05 | explicit condition and shortage fields | quantity equation and movement-condition tests |
| FR-PUR-06 | serial capture and active-holding uniqueness | request, historical and concurrent duplicate tests |
| FR-PUR-07 | idempotent inventory posting linked to receipt lines | retry and source trace tests |
| FR-PUR-08 | standalone receipt with reason and provisional cost | authorization and posting tests |
| FR-PUR-09 | linked reversal with stock, serial and cost dependency checks | successful and blocked reversal tests |

## Delivery sequence

1. Add IAM permissions and the Purchasing Officer role.
2. Add Purchasing, minimal Inventory receipt, and provisional Costing schema.
3. Implement purchase-order draft, update, issue, and outstanding cancellation actions.
4. Implement receipt capture, classification, tolerance approval, and serial validation.
5. Implement exactly-once stock and provisional-cost posting.
6. Implement standalone receipt and linked reversal workflows.
7. Add authorized JSON endpoints and the Blade/React purchasing workspace.
8. Add positive, negative, authorization, rollback, idempotency, and concurrency tests.
9. Execute AT-06/AT-07 and applicable BR rules in staging and attach evidence.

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
| AT-06 | Copy exact RS expected outcome | | Pass/Fail | |
| AT-07 | Copy exact RS expected outcome | | Pass/Fail | |
| Draft and issue order | Issued order is immutable and accurately calculated | | | |
| Partial and multiple receipts | Received/outstanding values remain exact | | | |
| Over receipt | Unauthorized overage fails; approved reason persists | | | |
| Condition classification | Stock posts to the selected conditions once | | | |
| Serialized receipt | Duplicate active serial cannot be received | | | |
| Standalone receipt | Supplier, reason, cost, and audit evidence persist | | | |
| Receipt reversal | Invalid dependency blocks; valid reversal compensates once | | | |

Add one row per applicable BR-01–BR-18 rule using the exact authoritative wording and attach cross-module evidence.
