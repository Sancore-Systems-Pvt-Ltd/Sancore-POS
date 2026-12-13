# Module boundaries

| Module | Responsibility |
| --- | --- |
| Organization | Company, branches and business configuration |
| Identity | Accounts, authentication, roles and permissions |
| Catalogue | Products, categories, units and identifiers |
| Pricing | Price lists, discounts and applicable pricing rules |
| Parties | Customer and supplier records |
| Purchasing | Purchase documents and receiving workflows |
| Sales | Sale documents and posting lifecycle |
| POS | Register and cashier workflows that invoke sales and payments |
| Payments | Tender, allocation and settlement records |
| Returns | Sales and purchase return workflows and references to original documents |
| Inventory | Stock movements, balances, transfers and stock adjustments |
| Costing | FIFO cost layers, consumption and valuation |
| Reporting | Read models and queries for operational and financial reports |
| Administration | System administration workflows built on the owning modules |
| Audit | Actor, action, time and change references for business audit trails |

Use domain names in namespaces and choose verb-led action names such as `PostSale`. Keep orchestration with the module that owns the workflow. POS calls Sales and Payments, while posted sales and purchase receipts call Inventory and Costing through their public actions. Inventory owns stock mutations and Costing owns valuation mutations. Pricing and Parties expose inputs to workflows that prepare or post documents. Reports read through queries or projections. Audit consumers record capture-safe event fields. Keep dependency direction explicit and avoid cycles by passing identifiers, value objects or DTOs across module boundaries.

## Operator Escalation for Unresolved Transactions (`NFR-24`)
1. **Ambiguous POS completion:** Use the POS recovery lookup (`GET /pos/completions/{key}`) before retrying; if still unresolved, record the `request_key`, register, and time and escalate to Store Manager / Administrator.
2. **Failed background jobs / backups:** Check `/notifications` (`administration.jobs.view`) and `storage/logs/laravel-*.log`; escalate repeated backup or queue failures to the operations owner.
3. **Closed period / valuation discrepancies:** Do not edit ledger tables directly; escalate to an Administrator to reopen the period (`administration.periods.reopen`) with a recorded reason and re-close after reconciliation.

Posting entry points are the owning domain actions: POS completes a sale through Sales and Payments, Purchasing receives through Inventory and Costing, and Payments records and allocates ledger entries. Reversals use the owning module's explicit reversal or return action, preserving the original posted record and linking the correcting event. Callers pass document IDs and request identities to these actions; they must not edit another module's posted tables directly. An unresolved posting is held for administrator review using its original request identity and audit record, following the [deployment and escalation runbook](../development/deployment-runbook.md).
