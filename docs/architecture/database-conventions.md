# Database conventions

- Use integer minor units or exact decimal values for money. Use fixed-precision decimal values for quantities and declare precision and scale on the schema. Keep values exact through API transport and PHP calculations. Centralize financial rounding with a defined scale, mode and calculation point.
- Use InnoDB, foreign keys, unique constraints and indexes to enforce integrity and support lock/query access paths. Keep migration SQL compatible with both MariaDB and MySQL 8.4. Verify engine-specific features on both servers.
- Post a financial or inventory operation inside one database transaction covering its document, payment allocations, stock movements and cost changes as applicable. Dispatch external work after commit.
- Record stock changes in a movement ledger with quantity, scope, source document and timestamp. Reconcile balance projections against that ledger. FIFO costing creates receipt layers and records which layers and amounts each issue consumed.
- Preserve posted records and historical prices, quantities and costs. Correct applicable transactions through linked reversals that retain the original reference.
- Enforce idempotency with database-backed unique keys scoped to the operation. A retry must return or locate the existing posting and reject a conflicting payload.
- Lock balance and cost-layer rows inside the transaction in stable order. Make availability checks under those locks, use constraints for duplicate prevention and keep retried transaction bodies safe from external side effects.
