# Customer and supplier records baseline (PAR / AT-05)

## Implementation status — 2026-12-02

Issue #5 is implemented as an additive Parties domain for the Laravel modular monolith. It provides shared person/business identities, customer and supplier roles, contacts, billing/shipping addresses, duplicate warnings, effective credit policies, separate receivable/payable ledgers, customer price-list eligibility, as-of statements, audit evidence, IAM controls, and a management workspace at `/parties`.

The exact external AT-05 and BR-01–BR-18 text is not stored in this repository. Staging sign-off must copy and execute the authoritative material; automated coverage does not by itself mark external acceptance passed.

## Boundary decisions

- A `party` is the shared person or business identity. It may have customer, supplier, or both roles.
- Existing catalogue suppliers are evolved in place and linked to parties, preserving preferred-supplier references and history.
- Parties owns master data, credit policy, assignments, duplicate review, and account subledgers.
- Sales, Purchasing, and Payments own their documents. They post immutable entries to the appropriate party ledger.
- Customer receivables and supplier payables use separate tables and allocations. A dual-role party is never automatically netted.
- Names and contact values generate warnings only. The system never auto-merges two records.
- Credit policies and customer price assignments are effective-dated. Overlapping periods are rejected.
- Deactivation retains all documents, ledgers, policies, and audit evidence while blocking new customer/supplier activity.

## Requirement traceability

| Requirement | Implementation | Verification |
| --- | --- | --- |
| FR-PAR-01 | shared party, individual/business type, customer account, contacts, addresses, terms, active status | create/search/page and persistence feature tests |
| FR-PAR-02 | supplier role extends existing catalogue supplier with party, payment terms, tax reference, active status | dual-role and migration tests |
| FR-PAR-03 | normalized name/contact detection, explicit acknowledgment, warning history, no merge | duplicate conflict and separate-record test |
| FR-PAR-04 | effective credit eligibility, limit, due period, hold, restricted permission | guard, limit, hold, and IAM tests |
| FR-PAR-05 | immutable account entries/allocations and date-filtered statements with unused credits | receivable/payable as-of tests |
| FR-PAR-06 | physically separate customer/supplier ledgers and allocation services | dual-role balance test |
| FR-PAR-07 | optional customer for pay-now; named active customer for credit/delivery; server-derived pricing | sample-sale integration test |
| FR-PAR-08 | deactivation flags identity and roles without deleting history; credit guard blocks inactive/held accounts | deactivation/history and credit tests |

## Security and business safeguards

- All routes require authentication, active identity, and a tracked session.
- View, customer management, supplier management, duplicate review, credit view/manage, and statements are separate permissions.
- The Accounts Officer role receives party and account permissions, but customer price-list assignment additionally requires Pricing management permission.
- Credit sales additionally require `credit_sales.post` and recheck the policy inside the sale transaction.
- Posting derives the effective customer price lists and recalculates the price server-side.
- Ledger entries are append-only through the domain service. Allocations require same account, same currency, opposite directions, and sufficient remaining amounts.
- Audit events record party, role, credit, price assignment, ledger, and allocation actions without storing secrets.

## Acceptance execution

Run `scripts/test-at05.ps1` against the isolated test database. Before issue closure, record staging URL/version, deployed commit, database version, test data, expected and actual results, tester and date. Attach the JUnit report and manually execute the authoritative AT-05 and applicable BR-01–BR-18 scenarios.

| Staging evidence | Recorded value |
| --- | --- |
| Staging URL | |
| Deployed commit/version | |
| Database engine/version | |
| Test data/reference | |
| Tester | |
| Test date (Asia/Colombo) | |

| Scenario | Expected | Actual | Result | Evidence |
| --- | --- | --- | --- | --- |
| AT-05 | Copy exact RS expected outcome | | Pass/Fail | |
| Customer/person and business records | Values save and reload | | | |
| Supplier and dual-role party | Roles share identity; balances remain separate | | | |
| Duplicate warning | Warning requires acknowledgment; no merge occurs | | | |
| Credit eligibility/limit/hold | Unauthorized or invalid credit is blocked atomically | | | |
| Walk-in, named customer, and delivery | Rules match settlement/delivery choice | | | |
| As-of statements | Entries and balances stop at selected date | | | |
| Deactivation/history | New activity blocked; historical evidence retained | | | |

Add one row per applicable BR-01–BR-18 rule using the exact authoritative wording and attach cross-module evidence.
