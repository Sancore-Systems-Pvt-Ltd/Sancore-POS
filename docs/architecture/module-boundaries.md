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
