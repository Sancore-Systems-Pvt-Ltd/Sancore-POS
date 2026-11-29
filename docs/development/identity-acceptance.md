# IAM acceptance (AT-02)

Issue #2 implements authentication, user lifecycle, roles, permissions, scopes, approvals, session revocation and read-only audit access.

## Requirement traceability

| Requirement | Evidence |
| --- | --- |
| FR-IAM-01 | Active/inactive authentication tests, generic password-reset response and reset-token tests |
| FR-IAM-02 | User creation, activation/deactivation, permanent user references and role assignment tests |
| FR-IAM-03 | Permission middleware on current module routes and positive/negative route tests |
| FR-IAM-04 | Separate permission codes for cost, margin, override, discount, credit, refund, cash and protected export actions |
| FR-IAM-05 | Location/register scope checks in queries and domain posting, including guessed identifier rejection |
| FR-IAM-06 | Exact, expiring, single-use approval and self-approval rejection tests |
| FR-IAM-07 | Logout, reset, administrator and deactivation revocation tests |
| FR-IAM-08 | Auditor mutation rejection and separate protected-export role test |

Run automated evidence with:

```powershell
.\scripts\test-at02.ps1
```

## Staging checks

1. Create a staff account and retrieve its password setup link from the configured mail transport.
2. Assign Cashier, a location and one register. Confirm another register is absent and direct requests are rejected.
3. Deactivate the signed-in cashier from an administrator session and confirm the cashier's next request signs out.
4. Request a price override, reject self-approval, approve as a different authorized user and consume it once at the exact approved price.
5. Sign in as Auditor. Confirm read views work while create, update and export requests are rejected unless the separate exporter role is assigned.
6. Record staging URL, commit, test data, tester, date, expected/actual outcomes and applicable BR-01–BR-18 evidence.
