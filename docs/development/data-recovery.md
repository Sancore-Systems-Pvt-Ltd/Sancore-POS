# Data import, portable exports and recovery

## Management workspace (`/data`)

Administrators (`manage-organization`) and authorized exporters (`protected_data.export`) can manage imports and portable exports from `/data` (`Settings → Data import & export`).

## CSV import templates & schemas (`FR-DAT-01`–`FR-DAT-04`)

Download blank CSV templates from `/data/import/opening-dues/template?party=<kind>`:

| Kind | Template query | Endpoint | Required CSV header |
|---|---|---|---|
| Items master | `?party=items` | `POST /data/import/items` | `sku,name,type,category_id,unit_id,sales_price_minor,purchase_price_minor,tracking_mode` |
| Parties master | `?party=parties` | `POST /data/import/parties` (`party=customer\|supplier`) | `account_number,display_name,type` |
| Opening stock | `?party=stock` | `POST /data/import/opening-stock` | `location_id,item_variant_id,quantity,unit_cost_minor` |
| Customer opening dues | `?party=customer` | `POST /data/import/opening-dues` (`party=customer`) | `customer_id,amount_minor,effective_date,currency` |
| Supplier opening dues | `?party=supplier` | `POST /data/import/opening-dues` (`party=supplier`) | `supplier_id,amount_minor,effective_date,currency` |

### Validation, preview and cut-off rules
- Post with `commit=false` (or omit `commit`) to preview without writing. The response includes `summary` (`total_rows`, `creates`, `updates`, `duplicates`, `rejected`, `reconciliation` totals) and per-row `status` (`create`, `duplicate`, `rejected`) with `reason`.
- Submit the identical file with `commit=true` to post atomically. Every committed batch is recorded in `data_import_batches` (by `sha256`) and `data_import_rows`; replaying an already-committed file hash is rejected.
- Amounts are integer minor currency units (`LKR 1,500.00 = 150000`). Opening stock quantities are positive integers.
- **Cut-off protection (`FR-DAT-04`):** Opening dues are rejected for any party with existing receivable/payable ledger entries on or before `effective_date`. Opening stock is rejected for any location/variant with existing `opening_stock` or `stock_movements` on or before `business_settings.inventory_start_date`.

## Portable CSV exports (`FR-DAT-05`)

All portable exports require `protected_data.export` and record an audit event (`party_exported` or `portable_exported`).

- **Party records:** `GET /data/export/parties?party=customer|supplier` → `id,account_number,display_name,active`
- **Dataset tables:** `GET /data/export/{dataset}` where `{dataset}` is one of:
  `items`, `variants`, `customers`, `suppliers`, `invoices`, `invoice-lines`, `customer-payments`, `supplier-bills`, `supplier-payments`, `receipts`, `stock-movements`, `receivable-entries`, `receivable-allocations`, `payable-entries`, `payable-allocations`, `audit`, `import-batches`, `import-rows`.
  Each dataset exports the documented table schema ordered by `id`, with CSV formula-injection escaping (`=`, `+`, `-`, `@`, tab, CR).

## Backup and recovery (`FR-DAT-06`, `AT-20`)

Run `php artisan pos:backup /secure/path/backup.zip` to capture a consistent MariaDB dump (`--single-transaction --routines --triggers`) and private attachment files (`storage/app/private`) with a SHA-256 `manifest.json`. The archive contains sensitive business data and should be stored with restricted access and encrypted storage. On Windows with XAMPP, the tools in `C:\xampp\mysql\bin` are detected automatically.

Before restoring, run `php artisan pos:restore /secure/path/backup.zip --verify-only`. For a recovery drill, configure an **empty** MariaDB schema and an empty private file directory, then run `php artisan pos:restore /secure/path/backup.zip --files-path=/isolated/private`. Omit `--files-path` only when restoring the actual deployment's `storage/app/private`. The command rejects a nonempty target, verifies every checksum, records the verification result in `data_recovery_verifications` (visible in `/data` and `/reports/import-jobs`), and requires environment secrets/configuration to be restored from the deployment's separate secret store.

The restore command has no automatic rollback if the database client fails partway through. In that event, discard the disposable target schema and retry with a clean one. Never point a recovery drill at the live schema.

On 13 December 2026, a test database backup was restored to an isolated empty MariaDB schema. The source and target each contained 135 tables and zero users and invoices. Three private files were restored with matching SHA-256 hashes. The test schema, restored files and temporary archive were removed after verification. A drill with representative business transactions and a deployment secret store remains necessary for full AT-20 acceptance.
