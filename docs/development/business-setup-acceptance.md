# Business setup acceptance

[Issue #1](https://github.com/Sancore-Systems-Pvt-Ltd/Sancore-POS/issues/1) tracks the business and register configuration baseline. The setup workspace provides whole-unit opening stock and a single-item sample sale for acceptance. When Sales, Purchasing, or Inventory posting is introduced, reuse the organization settings lock and the document number allocator in the posting transaction.

## Local verification

Run the full suite against the isolated test database described in [Automated testing](testing.md). For a manual check, use a disposable business database because the setup flow posts stock and sales.

From the repository root, run the AT-01 evidence script:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\test-at01.ps1 -Tester "Your name"
```

The script checks the database target before running the suite and exits nonzero on failure. It writes a Markdown summary and JUnit results under `storage/logs/at01-*`. Include the report for an agreed revision in the staging evidence. Automated receipt checks verify confirmation handling. Inspect the physical printout separately.

| Check | Example input | Expected result |
| --- | --- | --- |
| Business settings | LKR, Asia/Colombo, zero quantity decimal places, FIFO | Settings persist and the setup checklist reports them saved. |
| Register series | Active location and register, optional prefix `MAIN`, starting number `100` | The first sample sale receives `MAIN-SMP-R<register ID>-000100`. A prefix edit affects new documents, and the next number continues at `101`. An attempt to change the starting number after allocation is rejected. |
| Delegation and scope | Grant Store manager to one existing account and Cashier to another. Assign the cashier to one active register and its location. | A store manager can manage setup. The setup administrator can grant or revoke manager access. The cashier can sell at the assigned register. An unassigned register is rejected. |
| Opening stock and posting locks | Item `AT01-001`, quantity `10`, unit cost `10000`, selling price `25000`, all amounts in minor currency units | Opening stock posts at the selected location. Changing currency or the inventory start date subsequently returns a conflict. Receipt footer edits still succeed. |
| Tender and receipt | Active cash tender, test print on the intended register printer | Setup shows payment methods configured. Confirm printing after inspecting alignment and legibility. Editing the receipt configuration makes that register’s check pending again. |
| Sample transaction | Sell `2` units for `50000` minor units. Receive `60000` in cash. | Receipt shows total `50000`, cash received `60000`, change `10000`, movement `-2`, and verified reconciliation. Available stock is `8`. |
| Concurrent sales and retries | Run `DocumentNumberConcurrencyTest` and `SetupPostingTest` | Simultaneous sales receive distinct numbers. A retry with the same request identity returns its original receipt and does not deduct stock or record payment again. |
| Audit | Save settings, assign or remove staff, confirm printing, and post stock and a sale | Recent setup activity shows the actor, action, subject, and timestamp. Business settings audit details record submitted field names and the old and new protected values without storing contact details. |

## Protected settings after posting

The application supports FIFO valuation. Opening stock stores the currency, inventory start date, and valuation method it was posted under. Ordinary setup edits cannot change the base currency or inventory start date after stock has been posted. A change to valuation method requires valuation support and a controlled migration.

For a proposed change, agree on a cutover date and have the business owner approve the conversion rates, rounding rules, opening balances, and valuation treatment that apply. Rehearse on a restored copy. Reconcile stock quantities and valuation, retained posted documents, payment totals, and document sequences against a pre-cutover snapshot. Record the results and a rollback procedure, then schedule the approved production change with posting paused. Preserve historical document currency, amounts, and valuation. Changing only the settings row would leave existing opening stock and posted transactions inconsistent.

## Staging sign-off

Record the staging URL and deployed commit, test data, tester, and date. Run the checks above on the deployed build, including a physical test receipt, and record expected and actual results. Review BR-01–BR-18 from the requirements specification and record which rules apply to the tested workflows, the evidence for each applicable rule, and the cross-module effects. Close the issue after staging acceptance AT-01 passes and the evidence is attached to the issue or pull request.
