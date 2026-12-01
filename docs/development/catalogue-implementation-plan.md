# Catalogue baseline implementation plan (CAT / AT-03)

This document turns the catalogue issue and its four pinned CAT diagrams into an implementation plan and status record for the current Laravel 12, Blade, React, and TypeScript modular monolith. Code samples explain the important design patterns; the working source remains authoritative.

## Implementation status — 2026-12-01

The baseline described here is now implemented in the working tree:

- catalogue, supplier-reference, tax-profile, image-policy, and audit schema;
- Inventory officer IAM role and catalogue permission set;
- category-cycle protection, simple and matrix variants, SKU/barcode integrity, tracking locks, deactivation, search, price redaction, images, and audit events;
- same-origin JSON endpoints under `/catalogue` and the Blade/React catalogue workspace;
- preferred supplier reference maintenance as a minimal Parties bridge;
- opening-stock linkage to `item_variant_id`, legacy SKU backfill/compatibility, and active/tracking rechecks in setup posting;
- feature coverage under `tests/Feature/Catalogue`; and
- `scripts/test-at03.ps1` for isolated automated evidence.

The authoritative AT-03 and BR-01–BR-18 text is still external to this repository. Staging sign-off remains open until that exact material is executed and recorded.

## Scope and acceptance target

- Scope: baseline catalogue for goods, services, categories, brands, units, variants, identifiers, images, tracking policy, search, and deactivation.
- Actors: Inventory officer and Administrator.
- Existing prerequisites: SET/Organization and IAM.
- Acceptance target: AT-03 plus the applicable BR-01–BR-18 rules from the external requirements specification.
- Requirement IDs: FR-CAT-01 through FR-CAT-10.

The repository does not contain the text of AT-03 or BR-01–BR-18. Copy those authoritative scenarios into the staging evidence before sign-off; do not infer or mark them passed from this plan alone.

## Diagram review

Pinned source diagrams:

- [Use case](https://github.com/Sancore-Systems-Pvt-Ltd/Sancore-POS/blob/1dd76d0597af806773c6dcddd55c5ef198e6940e/docs/diagrams/CAT/use-case.svg)
- [Class](https://github.com/Sancore-Systems-Pvt-Ltd/Sancore-POS/blob/1dd76d0597af806773c6dcddd55c5ef198e6940e/docs/diagrams/CAT/class.svg)
- [ER](https://github.com/Sancore-Systems-Pvt-Ltd/Sancore-POS/blob/1dd76d0597af806773c6dcddd55c5ef198e6940e/docs/diagrams/CAT/er.svg)
- [Activity](https://github.com/Sancore-Systems-Pvt-Ltd/Sancore-POS/blob/1dd76d0597af806773c6dcddd55c5ef198e6940e/docs/diagrams/CAT/activity.svg)

The use case and activity diagrams define four operations: create an item or service, define variants and identifiers, validate barcode uniqueness and tracking, and search or deactivate. Every path starts with an authorization and validation guard; rejected work records a reason and must not post invalid data.

The class and ER diagrams define this ownership chain:

```text
Category 1 ── 0..* Item 1 ── 1..* SellableVariant/SKU
                                      ├── 0..* Identifier/Barcode
                                      ├── 0..* ProductImage
                                      ├── 0..* VariantAttributeValue
                                      └── 1 TrackingPolicy
```

Use `item_variants` for the diagram's `SKU` entity. A simple item receives one default variant, so all sellable identities use the same SKU, barcode, price, tracking, and stock integration path. A matrix item receives multiple variants. The parent `items` row is descriptive and never owns stock. This removes a dangerous split where some inventory postings reference an item and others reference a variant.

The diagrams are conceptual and do not specify category hierarchy fields, brands, units, prices, supplier links, audit data, normalized identifiers, combination uniqueness, or image metadata. The schema below adds those fields to meet the written requirements.

## Decisions and dependency boundaries

1. Use exact integer minor units for prices, matching the existing setup and sale code. Currency remains the SET singleton's base currency; it is not repeated on catalogue rows.
2. Use `decimal(18, 6)` for reorder quantities. Display precision comes from `business_settings.quantity_precision`.
3. Store SKU values uppercased and trimmed. Preserve barcode leading zeroes; normalize a barcode by trimming and uppercasing only. Do not cast identifiers to numbers.
4. Use `goods` and `service` item types. Services must use `untracked`, cannot receive opening stock, and report `available_quantity: null`.
5. Use `untracked`, `quantity`, and `serialized` tracking modes. Normal item editing may change the mode only before a stock posting exists. A future controlled migration must be a separate, audited inventory workflow.
6. Never expose an item-delete endpoint. Deactivation preserves transaction references and blocks new sale, purchase, and stock-entry selection.
7. Active barcode uniqueness is enforced in the database through a nullable unique lookup key, not only through a validation query. This remains safe under concurrent requests.
8. Category moves lock the category set and validate the proposed graph inside one transaction. This prevents self-parenting, descendant-parenting, and two concurrent moves that create a cycle.
9. Images are stored under generated names on the private `local` disk and served through an authorized controller. Validate MIME from file content, size, and per-variant count against administrator settings.
10. Return purchase defaults only to users with `catalogue.purchase_prices.view`; hiding a field in React is not authorization.

### Dependency resolution and future ownership

- Preferred supplier uses a stable baseline `suppliers` identity and foreign key rather than free text. The future Parties module should adopt and extend this table without changing referenced IDs.
- Available quantity is owned by Inventory. The implemented `StockAvailability` contract currently uses an `opening_stock` adapter; replace that adapter when the Inventory ledger/balance projection lands. Catalogue never updates quantities.
- Tax defaults use an opaque code validated against the baseline `tax_profiles` table. SET/Pricing should adopt and extend those identities; catalogue does not embed changing tax rates.

Recommended issue dependency line: `SET, IAM, PAR supplier identity, Inventory availability contract`.

## Requirement traceability

| Requirement | Planned implementation | Primary verification |
| --- | --- | --- |
| FR-CAT-01 | `items`, reference tables, defaults, item editor | Create/update feature tests and UI journey |
| FR-CAT-02 | self-referencing categories plus transactional graph validation | self-parent, descendant-parent, and concurrent-move tests |
| FR-CAT-03 | globally unique SKU and nullable unique active barcode key | duplicate SKU/barcode positive and negative tests |
| FR-CAT-04 | variant axes/values, generated combinations, sellable `item_variants` | combination and parent-no-stock tests |
| FR-CAT-05 | identifiers, private images, administrator image settings | MIME, size, count, authorization tests |
| FR-CAT-06 | tracking enum and service rules | all tracking modes and service stock rejection |
| FR-CAT-07 | posting-existence guard in variant update action | pre-post change succeeds; post-post change returns 409 |
| FR-CAT-08 | reorder and returns fields; PAR supplier foreign key | validation and supplier reference tests |
| FR-CAT-09 | indexed search plus availability and price projection | name/SKU/category/barcode search and price redaction tests |
| FR-CAT-10 | status endpoint only; posting services recheck active state | historical rows retained and inactive posting rejected |

## Proposed data model

### Core tables

| Table | Important columns and constraints |
| --- | --- |
| `categories` | `id`, nullable `parent_id`, `name`, normalized name, nullable unique root-name key, `description`, `active`, timestamps; FK restrict delete; unique `(parent_id, normalized_name)` and unique root-name key |
| `brands` | `id`, `name`, `active`, timestamps; unique normalized name |
| `units` | `id`, `code`, `name`, `allows_fractional`, `active`, timestamps; unique code |
| `items` | type, name, description, category/brand/unit FKs, default prices/tax/tracking, reorder/return/warranty/supplier defaults, active, timestamps |
| `item_attributes` | item FK, name, position; unique `(item_id, name)` |
| `item_attribute_values` | attribute FK, value, position; unique `(item_attribute_id, value)` |
| `item_variants` | item FK, globally unique SKU, `combination_key`, prices/tax/tracking and operational fields, `is_default`, active, timestamps; unique `(item_id, combination_key)` |
| `item_variant_values` | variant FK and attribute-value FK; composite primary key; action validates one value per item attribute |
| `item_identifiers` | variant FK, type, original value, normalized value, nullable unique `active_lookup_key`, active, timestamps |
| `product_images` | variant FK, disk/path, original name, MIME, bytes, alt text, sort order, timestamps |
| `catalogue_settings` | singleton row with max images, max bytes, and accepted MIME JSON |
| `catalogue_audit_events` | actor, action, subject type/id, safe JSON details, created timestamp and lookup indexes |

`item_variants.combination_key` should be a deterministic SHA-256 hash of sorted pairs such as `color=black|size=m`. Use `default` for a simple item's sole variant. The action, not the browser, computes the authoritative key.

### Representative migration snippet

Split the final implementation into logically named migrations if that makes rollback review easier. The snippet omits some indexes and all `down()` calls for readability.

```php
Schema::create('categories', function (Blueprint $table) {
    $table->id();
    $table->foreignId('parent_id')->nullable()
        ->constrained('categories')->restrictOnDelete();
    $table->string('name', 120);
    $table->string('normalized_name', 120);
    // Set to normalized_name only for a root category; otherwise null.
    $table->string('root_name_key', 120)->nullable()->unique();
    $table->text('description')->nullable();
    $table->boolean('active')->default(true);
    $table->timestamps();
    $table->index(['parent_id', 'active', 'name']);
    $table->unique(['parent_id', 'normalized_name']);
});

Schema::create('items', function (Blueprint $table) {
    $table->id();
    $table->string('type', 16); // goods|service
    $table->string('name', 160)->index();
    $table->text('description')->nullable();
    $table->foreignId('category_id')->constrained()->restrictOnDelete();
    $table->foreignId('brand_id')->nullable()->constrained()->restrictOnDelete();
    $table->foreignId('unit_id')->constrained()->restrictOnDelete();
    $table->unsignedBigInteger('default_sales_price_minor');
    $table->unsignedBigInteger('default_purchase_price_minor')->nullable();
    $table->string('default_tax_code', 50)->nullable();
    $table->string('default_tracking_mode', 16);
    $table->decimal('default_reorder_level', 18, 6)->nullable();
    $table->foreignId('preferred_supplier_id')->nullable()
        ->constrained('suppliers')->restrictOnDelete();
    $table->boolean('returnable')->default(true);
    $table->unsignedInteger('warranty_duration_days')->nullable();
    $table->boolean('active')->default(true);
    $table->timestamp('deactivated_at')->nullable();
    $table->foreignId('deactivated_by')->nullable()
        ->constrained('users')->restrictOnDelete();
    $table->timestamps();
});

Schema::create('item_variants', function (Blueprint $table) {
    $table->id();
    $table->foreignId('item_id')->constrained()->restrictOnDelete();
    $table->string('sku', 64)->unique();
    $table->char('combination_key', 64);
    $table->unsignedBigInteger('sales_price_minor');
    $table->unsignedBigInteger('purchase_price_minor')->nullable();
    $table->string('tax_code', 50)->nullable();
    $table->string('tracking_mode', 16);
    $table->decimal('reorder_level', 18, 6)->nullable();
    $table->foreignId('preferred_supplier_id')->nullable()
        ->constrained('suppliers')->restrictOnDelete();
    $table->boolean('returnable')->default(true);
    $table->unsignedInteger('warranty_duration_days')->nullable();
    $table->boolean('is_default')->default(false);
    $table->boolean('active')->default(true);
    $table->timestamps();
    $table->unique(['item_id', 'combination_key']);
    $table->index(['item_id', 'active']);
});

Schema::create('item_identifiers', function (Blueprint $table) {
    $table->id();
    $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
    $table->string('type', 24); // barcode|supplier|internal
    $table->string('value', 120);
    $table->string('normalized_value', 120);
    // Set only for an active barcode: "barcode:" + normalized value.
    $table->string('active_lookup_key', 160)->nullable()->unique();
    $table->boolean('active')->default(true);
    $table->timestamps();
    $table->index(['item_variant_id', 'type', 'active']);
    $table->index(['type', 'normalized_value']);
});
```

The baseline migration creates the minimal supplier identity before adding supplier foreign keys. A later Parties migration must preserve those IDs and references while adding richer supplier data.

### Existing opening stock bridge

The current `opening_stock` table stores only `sku` and `name` snapshots. Add nullable `item_variant_id`, backfill catalogue parents/default variants for distinct legacy SKUs, link every opening-stock row, verify no duplicate legacy SKU has conflicting names/tracking, and only then make the FK non-null for new catalogue-driven stock. Keep `sku` and `name` as transaction snapshots.

```php
Schema::table('opening_stock', function (Blueprint $table) {
    $table->foreignId('item_variant_id')->nullable()->after('location_id')
        ->constrained('item_variants')->restrictOnDelete();
    $table->index(['item_variant_id', 'location_id']);
});
```

Update `SetupPosting::openStock()` and `postSale()` to lock the linked item and variant and reject either if inactive. Reject services and untracked variants. Serialized opening stock needs serial identities and must not use the current quantity-only setup form.

## IAM changes

Add the Inventory officer system role and stable permissions. Administrator continues to receive all enum permissions through `PermissionCode::cases()`.

```php
// PermissionCode.php
case CatalogueView = 'catalogue.view';
case CatalogueItemsCreate = 'catalogue.items.create';
case CatalogueItemsUpdate = 'catalogue.items.update';
case CatalogueItemsDeactivate = 'catalogue.items.deactivate';
case CatalogueCategoriesManage = 'catalogue.categories.manage';
case CatalogueReferenceDataManage = 'catalogue.reference_data.manage';
case CataloguePurchasePricesView = 'catalogue.purchase_prices.view';
case CatalogueSettingsManage = 'catalogue.settings.manage';

// RoleCode.php
case InventoryOfficer = 'inventory_officer';
```

Grant Inventory officer every permission above except `catalogue.settings.manage`. Grant settings management to Administrator only. Middleware protects each route; actions repeat authorization where an identifier supplied by the client changes the resource or scope.

## Backend layout

```text
app/Domain/Catalogue/
├── Actions/
│   ├── CreateItem.php
│   ├── UpdateItem.php
│   ├── SetItemStatus.php
│   ├── GenerateVariants.php
│   ├── MoveCategory.php
│   ├── SaveIdentifier.php
│   └── StoreProductImage.php
├── Contracts/
│   ├── StockAvailability.php
├── Enums/ItemType.php, TrackingMode.php, IdentifierType.php
├── Models/...
├── Queries/SearchCatalogue.php
└── Services/CatalogueAudit.php, CombinationKey.php, IdentifierNormalizer.php

app/Http/Controllers/Catalogue/
app/Http/Requests/Catalogue/
resources/views/catalogue/index.blade.php
resources/js/catalogue/
tests/Feature/Catalogue/
tests/Unit/Catalogue/
```

Keep controllers limited to authorization, validated input, action/query invocation, and response mapping. All writes that span an item, variants, values, and identifiers run in one database transaction with retry count 3.

### Enum and invariant snippets

```php
enum TrackingMode: string
{
    case Untracked = 'untracked';
    case Quantity = 'quantity';
    case Serialized = 'serialized';
}

enum ItemType: string
{
    case Goods = 'goods';
    case Service = 'service';
}
```

Normalize before validation so uniqueness errors address the submitted fields:

```php
protected function prepareForValidation(): void
{
    $variants = collect($this->input('variants', []))->map(function (array $variant) {
        $variant['sku'] = strtoupper(trim((string) ($variant['sku'] ?? '')));
        $variant['identifiers'] = collect($variant['identifiers'] ?? [])->map(function (array $identifier) {
            $identifier['value'] = trim((string) ($identifier['value'] ?? ''));
            return $identifier;
        })->all();
        return $variant;
    })->all();

    $this->merge(['variants' => $variants]);
}
```

Enforce service behavior in the action even if the Form Request already checks it:

```php
if ($type === ItemType::Service && $variantData['tracking_mode'] !== TrackingMode::Untracked->value) {
    throw new BusinessRuleException('Service items must use untracked inventory.');
}
```

### Category-cycle guard

```php
public function handle(int $categoryId, ?int $parentId): void
{
    DB::transaction(function () use ($categoryId, $parentId) {
        $parents = Category::query()->lockForUpdate()->pluck('parent_id', 'id');
        abort_unless($parents->has($categoryId), 404);

        $cursor = $parentId;
        $seen = [];
        while ($cursor !== null) {
            if ($cursor === $categoryId || isset($seen[$cursor])) {
                throw new BusinessRuleException('A category cannot be its own ancestor.');
            }
            abort_unless($parents->has($cursor), 422);
            $seen[$cursor] = true;
            $cursor = $parents[$cursor];
        }

        Category::query()->whereKey($categoryId)->update(['parent_id' => $parentId]);
    }, 3);
}
```

### Barcode uniqueness guard

The database unique index is authoritative. Map duplicate-key exceptions for `active_lookup_key` to a stable conflict response without exposing SQL.

```php
$normalized = strtoupper(trim($data['value']));
$lookupKey = $data['type'] === 'barcode' && $data['active']
    ? 'barcode:'.$normalized
    : null;

ItemIdentifier::query()->updateOrCreate(
    ['id' => $identifierId],
    $data + [
        'normalized_value' => $normalized,
        'active_lookup_key' => $lookupKey,
    ],
);
```

The action should first provide a friendly 409 when it sees an existing active owner, then still rely on the unique constraint for a race:

```json
{
  "message": "Barcode 4791234567890 is already assigned to SKU TEA-500-BLK.",
  "code": "barcode_already_assigned"
}
```

### Tracking-mode lock

Hide persistence details behind an Inventory-owned contract when possible. During the opening-stock bridge, checking the FK is acceptable.

```php
if ($variant->tracking_mode !== $requestedMode
    && DB::table('opening_stock')->where('item_variant_id', $variant->id)->exists()) {
    throw new BusinessRuleException(
        'Tracking mode cannot change after stock has been posted. Use a controlled inventory migration.'
    );
}
```

The eventual controlled migration must pause posting, lock balances and serial rows, preserve movement history, reconcile before/after quantities, record approval and actor, and either commit completely or roll back completely. It is not a normal `PATCH` option.

### Route snippet

These are same-origin web routes. React sends `Accept: application/json`; Laravel session, tracked-session, CSRF, and permission middleware still apply.

```php
Route::prefix('catalogue')->name('catalogue.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [CataloguePageController::class, 'index'])
            ->middleware('permission:catalogue.view')->name('index');
        Route::get('/items', [ItemController::class, 'index'])
            ->middleware('permission:catalogue.view')->name('items.index');
        Route::get('/items/{item}', [ItemController::class, 'show'])
            ->middleware('permission:catalogue.view')->whereNumber('item')->name('items.show');
        Route::post('/items', [ItemController::class, 'store'])
            ->middleware('permission:catalogue.items.create')->name('items.store');
        Route::patch('/items/{item}', [ItemController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('item')->name('items.update');
        Route::patch('/items/{item}/status', [ItemStatusController::class, 'update'])
            ->middleware('permission:catalogue.items.deactivate')->whereNumber('item')->name('items.status');
        Route::post('/items/{item}/variants', [VariantController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('item')->name('variants.store');
        Route::patch('/variants/{variant}', [VariantController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('variants.update');
        Route::post('/variants/{variant}/identifiers', [IdentifierController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('identifiers.store');
        Route::patch('/identifiers/{identifier}', [IdentifierController::class, 'update'])
            ->middleware('permission:catalogue.items.update')->whereNumber('identifier')->name('identifiers.update');
        Route::post('/variants/{variant}/images', [ProductImageController::class, 'store'])
            ->middleware('permission:catalogue.items.update')->whereNumber('variant')->name('images.store');
        Route::get('/images/{image}/content', [ProductImageController::class, 'show'])
            ->middleware('permission:catalogue.view')->whereNumber('image')->name('images.show');
        Route::delete('/images/{image}', [ProductImageController::class, 'destroy'])
            ->middleware('permission:catalogue.items.update')->whereNumber('image')->name('images.destroy');
        Route::get('/barcodes/resolve', BarcodeController::class)
            ->middleware('permission:catalogue.view')->name('barcodes.resolve');
    });
```

Add the following reference routes, protected by `catalogue.view` for reads and the corresponding manage permission for writes:

```text
GET   /catalogue/categories
POST  /catalogue/categories
PATCH /catalogue/categories/{category}
PATCH /catalogue/categories/{category}/status
GET   /catalogue/brands
POST  /catalogue/brands
PATCH /catalogue/brands/{brand}
PATCH /catalogue/brands/{brand}/status
GET   /catalogue/units
POST  /catalogue/units
PATCH /catalogue/units/{unit}
PATCH /catalogue/units/{unit}/status
GET   /catalogue/suppliers
POST  /catalogue/suppliers
PATCH /catalogue/suppliers/{supplier}
PATCH /catalogue/suppliers/{supplier}/status
GET   /catalogue/settings
PATCH /catalogue/settings
```

Settings writes require `catalogue.settings.manage`. Route `/barcodes/resolve` must be declared before any unconstrained wildcard route at the same level.

## HTTP API contract

All JSON requests send:

```http
Accept: application/json
Content-Type: application/json
X-XSRF-TOKEN: <same-origin token managed by Axios>
```

Use `{ "data": ... }` for successful resources and `{ "data": [...], "meta": ... }` for collections. Use the existing Laravel validation response for 422 and the existing `BusinessRuleException` response for general 409 conflicts. Add stable `code` values for conflicts the UI handles specially.

### Endpoint summary

| Method and path | Purpose | Success |
| --- | --- | --- |
| `GET /catalogue` | Render the Blade shell and bootstrap permissions | `200 text/html` |
| `GET /catalogue/items` | Search/filter/paginate catalogue | `200` collection |
| `GET /catalogue/items/{id}` | Load editor detail | `200` resource |
| `POST /catalogue/items` | Atomically create item and initial variants | `201` resource |
| `PATCH /catalogue/items/{id}` | Update parent/defaults; never mutate posted history | `200` resource |
| `PATCH /catalogue/items/{id}/status` | Activate/deactivate item and its sale eligibility | `200` status resource |
| `POST /catalogue/items/{id}/variants` | Create selected new combinations | `201` variants |
| `PATCH /catalogue/variants/{id}` | Update SKU, prices, policy, or status subject to locks | `200` variant |
| `POST /catalogue/variants/{id}/identifiers` | Add identifier | `201` identifier |
| `PATCH /catalogue/identifiers/{id}` | Edit or deactivate identifier | `200` identifier |
| `POST /catalogue/variants/{id}/images` | Multipart image upload | `201` image |
| `GET /catalogue/images/{id}/content` | Authorized private image stream | `200` file response |
| `DELETE /catalogue/images/{id}` | Remove image metadata/file and audit | `204` |
| `GET /catalogue/barcodes/resolve?value=...` | Resolve one active barcode | `200` sellable; `404` missing |
| `GET/POST/PATCH /catalogue/categories...` | Read and manage category tree/status | `200/201` |
| `GET/POST/PATCH /catalogue/brands...` | Read and manage brands/status | `200/201` |
| `GET/POST/PATCH /catalogue/units...` | Read and manage units/status | `200/201` |
| `GET/PATCH /catalogue/settings` | Read/update image policy | `200` |
| `GET/POST/PATCH /catalogue/suppliers...` | Maintain the baseline preferred-supplier identity bridge | `200/201` |

### Search request and response

```http
GET /catalogue/items?query=tea&category_id=4&status=active&page=1&per_page=25
```

`query` matches item name, exact/prefix SKU, category name, and normalized barcode. Default `status=active`; permitted administrators may request `inactive` or `all`. Cap `per_page` at 100.

```json
{
  "data": [
    {
      "id": 81,
      "type": "goods",
      "name": "Ceylon Tea",
      "category": {"id": 4, "name": "Tea", "path": "Beverages / Tea"},
      "brand": {"id": 7, "name": "SanCore"},
      "unit": {"id": 2, "code": "EA", "name": "Each"},
      "active": true,
      "variants": [
        {
          "id": 220,
          "sku": "TEA-500-BLK",
          "attributes": {"Pack": "500 g", "Type": "Black"},
          "barcodes": ["4791234567890"],
          "sales_price_minor": 125000,
          "purchase_price_minor": 90000,
          "tracking_mode": "quantity",
          "available_quantity": "18.000000",
          "active": true
        }
      ]
    }
  ],
  "meta": {"current_page": 1, "per_page": 25, "total": 1, "last_page": 1}
}
```

Omit `purchase_price_minor` when the caller lacks `catalogue.purchase_prices.view`. `available_quantity` is a decimal string, not a JSON float. It is `null` for services/untracked variants.

### Create-item request

For a simple item, send one variant with an empty `attributes` object. For a matrix item, the client previews the Cartesian product, the user chooses combinations, and the server revalidates every combination.

```json
{
  "type": "goods",
  "name": "Ceylon Tea",
  "description": "Retail tea packs",
  "category_id": 4,
  "brand_id": 7,
  "unit_id": 2,
  "defaults": {
    "sales_price_minor": 125000,
    "purchase_price_minor": 90000,
    "tax_code": "VAT_STANDARD",
    "tracking_mode": "quantity",
    "reorder_level": "5.000000",
    "preferred_supplier_id": 31,
    "returnable": true,
    "warranty_duration_days": null
  },
  "attributes": [
    {"name": "Pack", "values": ["250 g", "500 g"]},
    {"name": "Type", "values": ["Black", "Green"]}
  ],
  "variants": [
    {
      "sku": "TEA-500-BLK",
      "attributes": {"Pack": "500 g", "Type": "Black"},
      "sales_price_minor": 125000,
      "purchase_price_minor": 90000,
      "tax_code": "VAT_STANDARD",
      "tracking_mode": "quantity",
      "reorder_level": "5.000000",
      "preferred_supplier_id": 31,
      "returnable": true,
      "warranty_duration_days": null,
      "identifiers": [
        {"type": "barcode", "value": "4791234567890", "active": true}
      ],
      "active": true
    }
  ],
  "active": true
}
```

Representative validation limits:

- name 1–160 characters; description at most 5,000.
- SKU 1–64 characters, uppercase `[A-Z0-9._-]`, globally unique.
- at most 3 variant axes, 50 values per axis, and 500 selected combinations per request.
- prices from 0 to the agreed maximum safe integer; purchase price nullable.
- reorder level decimal with at most 6 places and nonnegative.
- warranty days nullable, 1–36,500; only when returnable if that matches the RS business rule.
- identifiers at most 25 per variant and value at most 120 characters.
- referenced category, brand, unit, tax profile, and supplier must be active.

### Create-item response

```http
HTTP/1.1 201 Created
Location: /catalogue/items/81
```

```json
{
  "data": {
    "id": 81,
    "name": "Ceylon Tea",
    "type": "goods",
    "active": true,
    "variants": [
      {"id": 220, "sku": "TEA-500-BLK", "tracking_mode": "quantity", "active": true}
    ],
    "created_at": "2026-12-01T10:30:00+05:30",
    "updated_at": "2026-12-01T10:30:00+05:30"
  }
}
```

### Status request and response

```json
{"active": false, "reason": "Discontinued by supplier"}
```

```json
{
  "data": {
    "id": 81,
    "active": false,
    "deactivated_at": "2026-12-01T11:00:00+05:30",
    "deactivated_by": 9
  }
}
```

Deactivating a parent makes every child variant ineligible for new transactions without rewriting historical variant rows. React must confirm the action and explain that history remains visible. Re-activation must revalidate category, unit, brand, tax profile, supplier, SKU, and barcode eligibility.

### Update and reference-data request bodies

`PATCH /catalogue/items/{id}` changes parent description and defaults only. Variants and identifiers use their dedicated endpoints, preventing an accidental omission in a large nested form from deleting identities.

```json
{
  "name": "Ceylon Tea Retail Packs",
  "description": "Updated retail description",
  "category_id": 4,
  "brand_id": 7,
  "unit_id": 2,
  "defaults": {
    "sales_price_minor": 127500,
    "purchase_price_minor": 91000,
    "tax_code": "VAT_STANDARD",
    "tracking_mode": "quantity",
    "reorder_level": "6.000000",
    "preferred_supplier_id": 31,
    "returnable": true,
    "warranty_duration_days": null
  }
}
```

`PATCH /catalogue/variants/{id}` accepts only fields present in the request and returns the complete variant. SKU and tracking changes run their history guards.

```json
{
  "sku": "TEA-500-BLACK",
  "sales_price_minor": 127500,
  "purchase_price_minor": 91000,
  "tax_code": "VAT_STANDARD",
  "tracking_mode": "quantity",
  "reorder_level": "6.000000",
  "preferred_supplier_id": 31,
  "returnable": true,
  "warranty_duration_days": null,
  "active": true
}
```

`POST /catalogue/items/{id}/variants` uses the same per-variant shape as item creation and returns `{"data": [<created variants>]}` with 201. It may reference only axes/values already declared for that item; changing an axis after variants or stock exist requires its own guarded workflow.

Identifier create/update bodies are small and explicit:

```json
{"type": "barcode", "value": "04791234567890", "active": true}
```

```json
{
  "data": {
    "id": 901,
    "variant_id": 220,
    "type": "barcode",
    "value": "04791234567890",
    "active": true
  }
}
```

Category, brand, unit, and settings bodies:

```jsonc
// POST/PATCH category
{"name": "Tea", "description": "Tea products", "parent_id": 2, "active": true}

// POST/PATCH brand
{"name": "SanCore", "active": true}

// POST/PATCH unit
{"code": "EA", "name": "Each", "allows_fractional": false, "active": true}

// PATCH status for category/brand/unit
{"active": false, "reason": "No longer used"}

// PATCH catalogue settings (Administrator)
{
  "max_images_per_variant": 8,
  "max_image_bytes": 5242880,
  "accepted_image_mime_types": ["image/jpeg", "image/png", "image/webp"]
}
```

Creates return 201 with `{"data": <saved resource>}`. Updates return 200 with the complete saved resource. Reference-data deactivation must return 409 when it would make an active item invalid; alternatively deactivate the dependent items explicitly first. Category movement uses the category body's `parent_id` and returns `category_cycle` on a cycle.

### Image request and response

```http
POST /catalogue/variants/220/images
Content-Type: multipart/form-data

image=<binary>
alt_text=Front of tea package
sort_order=1
```

```json
{
  "data": {
    "id": 55,
    "variant_id": 220,
    "url": "/catalogue/images/55/content",
    "mime_type": "image/webp",
    "bytes": 248110,
    "alt_text": "Front of tea package",
    "sort_order": 1
  }
}
```

The configured MIME list should start with `image/jpeg`, `image/png`, and `image/webp`. SVG is excluded by default because active content needs a separate sanitization policy.

### Barcode resolution

```http
GET /catalogue/barcodes/resolve?value=4791234567890
```

```json
{
  "data": {
    "item_id": 81,
    "variant_id": 220,
    "sku": "TEA-500-BLK",
    "name": "Ceylon Tea — 500 g / Black",
    "sales_price_minor": 125000,
    "tracking_mode": "quantity",
    "available_quantity": "18.000000"
  }
}
```

Only an active identifier whose item and variant are both active resolves. Return 404 for inactive or unknown values so inactive identities cannot enter new transactions.

### Error responses

Validation, HTTP, and business conflicts have distinct meanings:

```json
// 422 validation_error (Laravel default)
{
  "message": "The variants.0.sku has already been taken.",
  "errors": {
    "variants.0.sku": ["The variants.0.sku has already been taken."]
  }
}
```

```json
// 409 barcode_already_assigned
{
  "message": "Barcode 4791234567890 is already assigned to SKU TEA-250-GRN.",
  "code": "barcode_already_assigned"
}
```

```json
// 409 tracking_mode_locked
{
  "message": "Tracking mode cannot change after stock has been posted. Use a controlled inventory migration.",
  "code": "tracking_mode_locked"
}
```

```json
// 409 category_cycle
{
  "message": "A category cannot be its own ancestor.",
  "code": "category_cycle"
}
```

Other expected statuses:

| Status | Meaning |
| --- | --- |
| `401` | no valid authenticated/tracked session |
| `403` | permission denied; no write or sensitive price data returned |
| `404` | resource/barcode missing or unavailable to the workflow |
| `409` | current persisted state conflicts with an otherwise valid request |
| `413` | web server/PHP upload limit exceeded before Laravel validation |
| `422` | request field or referenced-active-record validation failed |
| `429` | throttled repeated search/upload request if limits are configured |
| `500` | generic unexpected failure; log correlation and safe identifiers only |

Never include SQL, paths, request bodies, image contents, session IDs, or credentials in errors or audit details.

The current `BusinessRuleException` always emits `business_rule_violation`. Extend it compatibly so existing one-argument calls retain that default while catalogue conflicts can expose stable codes:

```php
final class BusinessRuleException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $ruleCode = 'business_rule_violation',
    ) {
        parent::__construct($message);
    }
}

// bootstrap/app.php renderer
return response()->json([
    'message' => $message,
    'code' => $exception->ruleCode,
], 409);
```

Example: `throw new BusinessRuleException($message, 'tracking_mode_locked');`.

## Frontend plan

The current application uses Blade pages with React/TypeScript for interaction. Keep that architecture: render an authorized Blade shell and mount one catalogue React root. Do not introduce a second SPA router for this issue.

### Page and components

```text
resources/views/catalogue/index.blade.php
resources/js/catalogue/
├── CatalogueApp.tsx
├── api.ts
├── types.ts
├── components/
│   ├── ItemSearch.tsx
│   ├── ItemTable.tsx
│   ├── ItemEditor.tsx
│   ├── VariantMatrixBuilder.tsx
│   ├── VariantEditor.tsx
│   ├── IdentifierEditor.tsx
│   ├── ImageManager.tsx
│   ├── CategoryTree.tsx
│   └── StatusDialog.tsx
└── hooks/useCatalogue.ts
```

Blade bootstraps only non-sensitive reference data and permission booleans. It must not include purchase prices for a user lacking the permission.

```blade
<div id="catalogue-app"
     data-bootstrap='@json($catalogueBootstrap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)'>
</div>
```

Mount React from the existing `resources/js/app.tsx` entry point:

```tsx
import { createRoot } from 'react-dom/client';
import { CatalogueApp } from './catalogue/CatalogueApp';
import type { CatalogueBootstrap } from './catalogue/types';

const root = document.querySelector<HTMLElement>('#catalogue-app');
if (root) {
    const bootstrap = JSON.parse(root.dataset.bootstrap ?? '{}') as CatalogueBootstrap;
    createRoot(root).render(<CatalogueApp bootstrap={bootstrap} />);
}
```

### Typed client snippet

```ts
export type TrackingMode = 'untracked' | 'quantity' | 'serialized';
export type ItemType = 'goods' | 'service';

export interface ApiError {
    message: string;
    code?: string;
    errors?: Record<string, string[]>;
}

export async function createItem(payload: CreateItemRequest): Promise<ItemDetail> {
    const response = await axios.post<{ data: ItemDetail }>('/catalogue/items', payload, {
        headers: { Accept: 'application/json' },
    });
    return response.data.data;
}
```

### Interaction rules

- Search is debounced by 250–350 ms, cancels the previous request, syncs filters to the URL, and keeps server pagination authoritative.
- Selecting `service` immediately fixes tracking to `untracked` and hides reorder/stock controls; the server repeats the rule.
- The variant matrix shows the combination count before creation and requires an SKU for every selected combination.
- Barcode entry keeps leading zeroes and shows the owning SKU when a 409 conflict occurs.
- Price inputs display base-currency major units but convert to integer minor units with a shared exact parser; never use floating-point multiplication for the authoritative request value.
- Image controls show configured types/count/size before upload and retain server validation beside the field.
- Deactivation uses a confirmation dialog, states that history remains, and refreshes search after success.
- All controls work by keyboard, labels are explicit, errors use `aria-describedby`, async status uses `aria-live`, and focus moves to the first invalid field.
- Permission booleans control affordances only. A direct request without permission must still receive 403.

## User journeys

### 1. Create a simple quantity-tracked good

1. Inventory officer opens `/catalogue`; IAM verifies active identity, tracked session, and `catalogue.view`.
2. Officer chooses **New item**, type `goods`, and enters descriptive/default data.
3. With no axes, UI creates one default variant and requires its SKU; officer may add barcodes.
4. `POST /catalogue/items` validates active references, tax/supplier lookups, SKU, barcode uniqueness, and tracking rules.
5. One transaction creates the item, default variant, identifiers, and audit event.
6. UI receives 201, opens the saved detail, and the variant becomes eligible for catalogue selection and quantity stock posting.

### 2. Create variant combinations

1. Officer enters axes such as Pack and Type.
2. UI previews the Cartesian product and lets the officer select combinations.
3. Officer supplies each variant's SKU, identifiers, prices, and tracking details.
4. Server recomputes combination keys, rejects duplicate/missing values, and writes all variants atomically.
5. Stock consumers reference only `item_variant_id`; the parent never has a balance.

### 3. Resolve a barcode conflict

1. Officer scans/types a barcode as a string.
2. Server normalizes without removing leading zeroes and checks its active lookup key.
3. If another variant owns it, response is 409 `barcode_already_assigned`; no item/variant/identifier rows from that transaction persist.
4. UI displays the owning SKU and leaves the entered value editable.

### 4. Search and inspect availability

1. User searches by name, SKU, category, or barcode.
2. Query returns active items by default, flattened enough to show each matching sellable variant.
3. Catalogue reads availability through `StockAvailability`; it never computes or mutates stock itself.
4. Sales price is shown to authorized catalogue users; purchase price is omitted without its distinct permission.

### 5. Deactivate a transacted item

1. Officer or Administrator confirms deactivation with a reason.
2. Server locks the item, records inactive status and audit evidence, and preserves all identities and historical references.
3. Search excludes it by default. Existing receipts/history still resolve the saved item/variant identity or snapshots.
4. Sale, purchase, and opening-stock actions lock and recheck item and variant status; a stale browser request receives 409/404 and creates no posting.

### 6. Attempt a tracking change after posting

1. Officer changes a variant from `quantity` to `serialized`.
2. Action asks the Inventory contract whether any posting/history exists while the relevant row is locked.
3. If history exists, response is 409 `tracking_mode_locked`; no field changes.
4. Administrator is not allowed to bypass this through the ordinary editor. A separately approved controlled migration is required.

## Search and query implementation notes

- Index `items(name, active)`, `item_variants(sku)`, category name, and identifier `(type, normalized_value)`.
- Prefer exact barcode/SKU branches before fuzzy name/category branches.
- Escape SQL wildcard characters in user search terms and use bound parameters.
- Eager-load only fields needed by the page; batch availability by variant IDs to avoid N+1 queries.
- Keep a hard result/page cap. A blank query must still paginate.
- Category path may be built from a small cached tree or a compatible recursive query, but invalid/cyclic data must fail safely.
- Search response serialization is the final price-permission boundary.

## Audit evidence

Record at minimum:

- `item_created`, `item_updated`, `item_activated`, `item_deactivated`;
- `variant_created`, `variant_updated`, `variant_activated`, `variant_deactivated`;
- `identifier_added`, `identifier_updated`, `identifier_deactivated`;
- `category_created`, `category_moved`, `category_deactivated`;
- `image_added`, `image_removed`; and
- `catalogue_settings_updated`.

Details contain safe changed-field names, IDs, reason, previous/new status, and correlation ID where useful. Do not store whole requests, image paths exposed to users, binary content, or sensitive supplier/pricing payloads. Write the audit event in the same transaction as the catalogue change.

## Automated test plan

Use `RefreshDatabase` against the isolated MySQL/MariaDB-compatible test schema.

### Feature tests

- guest, inactive account, revoked session, Cashier, Inventory officer, and Administrator access matrix;
- create simple goods, services, and a variant matrix;
- service with quantity/serialized tracking rejected;
- inactive category/brand/unit/tax/supplier references rejected;
- duplicate SKU rejected by validation and by a concurrent database race;
- active barcode resolves exactly one variant; duplicate active barcode rejected; inactive barcode does not resolve;
- category self-parent and descendant-parent rejected without partial writes;
- variant combination cannot repeat and cannot use values from another item;
- image valid upload, wrong MIME, oversized file, excessive count, unauthorized content read, and deletion audit;
- search by each required key, pagination cap, inactive default exclusion, quantity aggregation, and purchase-price redaction;
- tracking changes before posting and is locked after opening stock/movement exists;
- parent item never appears as a stock owner;
- deactivated identity remains referenced historically and cannot enter new setup sale/opening stock;
- transaction rollback leaves no parent when a nested variant/identifier is invalid;
- audit records actor/action/subject without unsafe payload data.

Example tests:

```php
public function test_active_barcode_can_resolve_only_one_sellable_variant(): void
{
    $first = ItemVariant::factory()->create();
    $second = ItemVariant::factory()->create();

    ItemIdentifier::factory()->for($first)->create([
        'type' => 'barcode',
        'value' => '04791234567890',
        'normalized_value' => '04791234567890',
        'active_lookup_key' => 'barcode:04791234567890',
        'active' => true,
    ]);

    $this->actingAs($this->inventoryOfficer())
        ->postJson("/catalogue/variants/{$second->id}/identifiers", [
            'type' => 'barcode', 'value' => '04791234567890', 'active' => true,
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'barcode_already_assigned');
}

public function test_tracking_mode_is_locked_after_stock_posting(): void
{
    $variant = ItemVariant::factory()->quantityTracked()->create();
    OpeningStock::factory()->for($variant, 'variant')->create();

    $this->actingAs($this->inventoryOfficer())
        ->patchJson("/catalogue/variants/{$variant->id}", ['tracking_mode' => 'serialized'])
        ->assertConflict()
        ->assertJsonPath('code', 'tracking_mode_locked');

    $this->assertSame('quantity', $variant->fresh()->tracking_mode);
}
```

### Unit tests

- identifier normalization preserves zeroes;
- combination key is order-independent and collision-resistant for the supported input;
- money major/minor parser rejects excess precision and unsafe values;
- category graph validator handles deep trees and corrupted cycles;
- service/tracking invariant;
- availability adapter aggregation.

### Required commands

```powershell
php artisan config:clear
php artisan migrate --env=testing
php artisan test
php vendor/bin/pint --test
composer check-platform-reqs
npm.cmd run typecheck
npm.cmd run build
```

## Delivery sequence

1. Confirm AT-03/BR text and resolve supplier, tax-profile, and availability contracts.
2. Add IAM permissions/Inventory officer role and verify seed idempotency.
3. Add catalogue schema, models, factories, enums, normalization, and audit service.
4. Implement categories/reference data and cycle-safe movement.
5. Implement atomic item/default-variant creation and updates.
6. Add matrix variants, identifiers, database-backed barcode uniqueness, and images.
7. Add search/read projections with availability and price redaction.
8. Add the opening-stock bridge and hard active/tracking checks in every existing posting path.
9. Build the Blade/React catalogue workspace and error handling.
10. Complete positive, negative, authorization, concurrency, and cross-module tests.
11. Run AT-03 in staging and attach evidence.

Do not split the change so an intermediate deployment lets stock postings reference both free-text SKUs and unlinked variants without a verified compatibility path.

## AT-03 staging evidence template

| Field | Recorded value |
| --- | --- |
| Staging URL | |
| Deployed commit/version | |
| Database engine/version | |
| Test data set/reference | |
| Tester | |
| Test date (Asia/Colombo) | |

| Scenario / requirement | Expected | Actual | Result | Evidence link |
| --- | --- | --- | --- | --- |
| AT-03 | Copy exact RS expected outcome | | Pass/Fail | |
| FR-CAT-01 | Item/service data persists and reloads accurately | | | |
| FR-CAT-02 | Valid hierarchy saves; cycle is rejected atomically | | | |
| FR-CAT-03 | SKU and active barcode identities are unambiguous | | | |
| FR-CAT-04 | Selected variants exist; parent owns no stock | | | |
| FR-CAT-05 | Identifier/image limits and formats apply | | | |
| FR-CAT-06 | Tracking modes apply; service creates no stock | | | |
| FR-CAT-07 | Posted variant tracking change is blocked | | | |
| FR-CAT-08 | Reorder/supplier/return/warranty values persist | | | |
| FR-CAT-09 | All required searches show permitted price/quantity | | | |
| FR-CAT-10 | Inactive item is retained but blocked from new posting | | | |

Add one row per applicable BR-01–BR-18 rule with the exact rule text, cross-module impact, expected result, actual result, and evidence. At minimum, inspect Organization/SET, IAM, Parties, Pricing/tax, Purchasing, Sales/POS, Inventory, Costing, Returns, Reporting, and Audit effects.

## Definition-of-done gate

- Every FR-CAT checklist row has an automated test and staging evidence.
- Exact AT-03 steps pass on the deployed revision.
- Applicable BR-01–BR-18 rules are quoted from the authoritative RS and evidenced.
- Inventory officer and Administrator succeed only within granted permissions; all negative IAM cases leave no write.
- Database constraints protect SKU, combination, FK, and active barcode integrity under concurrency.
- No normal endpoint deletes an item identity or changes posted tracking mode.
- Existing opening stock/sample sales use linked variants and recheck active state inside posting transactions.
- PHP tests, Pint, platform checks, TypeScript checks, and production asset build pass.
- Version, test data, expected/actual results, tester, date, and evidence links are attached to the issue or pull request.
