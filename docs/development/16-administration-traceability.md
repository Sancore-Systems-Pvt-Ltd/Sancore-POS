# Issue #16: documents, audit and administration — requirements traceability

Requirement IDs come from *SC POS INV RS 001, version 1.0* (section 8.2, NFR-13, NFR-20, AT-18).
Tests are in `tests/Feature/Acceptance/AdministrationAcceptanceTest.php`.

| FR | Requirement (short) | Status | Where | Test |
|---|---|---|---|---|
| FR-ADM-01 | Receipt and A4 invoice templates | Met | `/pos/receipts/{invoice}` (80 mm, existing); `/sales/invoices/{invoice}` (A4, `InvoiceDocumentController`) | `test_at18_a4_invoice_shows_business_document_lines_taxes_tenders_and_balance` |
| FR-ADM-02 | Attachments on parties and transactions with type/size limits and parent permissions | Met | `AttachmentService`, `<x-attachments>` on parties, sales orders, invoices, payments, returns, cash sessions, stock counts | `test_at18_attachments_follow_parent_permissions_and_limits_and_never_reverse_postings` |
| FR-ADM-03 | Audit of login, postings, reversals, master data, approvals, roles, reprints, exports, configuration | Met (exports arrive with #15) | `audit_log` view over all 8 module audit tables; failed sign-ins now audited | `test_at18_audit_log_is_unified_read_only_and_never_stores_credentials` |
| FR-ADM-04 | Time, business date, actor, record, action, reason, before/after; no credentials | Met | `AuditRedactor` on every audit writer and on display; `/audit`, `/audit/{source}/{id}` | same |
| FR-ADM-05 | Closed periods block backdating; reopening only by an administrator with a reason | Met | `ReportingPeriodService::reopen`, permission `administration.periods.reopen`; `PeriodGuard` now also covers supplier bills, supplier payments/credits and customer payments | `test_at18_only_an_administrator_reopens_a_closed_period_with_a_reason` |
| FR-ADM-06 | Low stock, overdue balance, approval and failed job notifications linked to the source | Met | `NotificationCenter`, `/notifications`, nav badge; failed jobs need `administration.jobs.view` | `test_at18_notifications_are_scoped_link_to_their_source_and_clear_when_resolved` |
| FR-ADM-07 | Deleting drafts or attachments never reverses a transaction | Met | Attachment removal is a recorded soft removal; posted tables use restrict-on-delete keys | attachments test (`postingSnapshot`) |
| NFR-13 | Attachments validated, outside executable paths, authorised retrieval only | Met | Private disk, sniffed type plus extension check, forced download with `nosniff` and `default-src 'none'` | attachments test |
| NFR-20 | Audit protected against ordinary changes | Met | Database triggers make every audit table append-only | audit test |

Also closes the FR-VAL-04 gap from #14: reopening flags the period (`revaluation_required`) and the
valuation screens until it is closed again; the re-close audit records the closing value before and after.

## Notes

- Audit tables can only be changed by dropping the triggers, which needs database-administrator access
  outside the application. Any such maintenance must be recorded separately (NFR-20).
- Notifications are computed from current records, so they clear themselves when resolved; the nav badge
  is cached for 60 seconds per user.
