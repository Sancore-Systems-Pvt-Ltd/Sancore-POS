<?php

namespace Tests\Feature\Catalogue;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_officer_can_create_and_search_a_simple_item(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);

        $response = $this->actingAs($officer)->postJson('/catalogue/items', $this->itemPayload());

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Ceylon Tea')
            ->assertJsonPath('data.variants.0.sku', 'TEA-500')
            ->assertJsonPath('data.variants.0.identifiers.0.value', '04791234567890')
            ->assertJsonPath('data.variants.0.available_quantity', '0.000000');
        $this->assertDatabaseHas('items', ['name' => 'Ceylon Tea', 'type' => 'goods', 'active' => true]);
        $this->assertDatabaseHas('item_variants', ['sku' => 'TEA-500', 'tracking_mode' => 'quantity']);
        $this->assertDatabaseHas('item_identifiers', ['active_lookup_key' => 'barcode:04791234567890']);
        $this->assertDatabaseHas('catalogue_audit_events', ['actor_id' => $officer->id, 'action' => 'item_created']);

        $this->getJson('/catalogue/items?query=04791234567890')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.variants.0.sku', 'TEA-500');
        $this->getJson('/catalogue/barcodes/resolve?value=04791234567890')
            ->assertOk()->assertJsonPath('data.variant_id', $response->json('data.variants.0.id'));
    }

    public function test_variant_matrix_is_atomic_and_active_barcode_is_unique(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $matrix = $this->itemPayload([
            'attributes' => [
                ['name' => 'Size', 'values' => ['Small', 'Large']],
                ['name' => 'Colour', 'values' => ['Black']],
            ],
            'variants' => [
                $this->variant('TEA-S-BLK', ['Size' => 'Small', 'Colour' => 'Black'], '1111111111111'),
                $this->variant('TEA-L-BLK', ['Size' => 'Large', 'Colour' => 'Black'], '2222222222222'),
            ],
        ]);

        $this->actingAs($officer)->postJson('/catalogue/items', $matrix)
            ->assertCreated()->assertJsonCount(2, 'data.variants');
        $this->postJson('/catalogue/items', $this->itemPayload([
            'name' => 'Conflicting Tea',
            'variants' => [$this->variant('OTHER-TEA', [], '1111111111111')],
        ]))->assertConflict()->assertJsonPath('code', 'barcode_already_assigned');
        $this->assertDatabaseMissing('items', ['name' => 'Conflicting Tea']);

        $invalid = $this->itemPayload([
            'name' => 'Invalid Matrix',
            'attributes' => [['name' => 'Size', 'values' => ['Small']]],
            'variants' => [$this->variant('INVALID-ONE', ['Colour' => 'Black'])],
        ]);
        $this->postJson('/catalogue/items', $invalid)
            ->assertConflict()->assertJsonPath('code', 'invalid_variant_combination');
        $this->assertDatabaseMissing('items', ['name' => 'Invalid Matrix']);
    }

    public function test_category_cycle_is_rejected_without_changing_the_tree(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $this->actingAs($officer);
        $root = $this->postJson('/catalogue/categories', [
            'name' => 'Beverages', 'description' => null, 'parent_id' => null, 'active' => true,
        ])->assertCreated()->json('data.id');
        $child = $this->postJson('/catalogue/categories', [
            'name' => 'Tea', 'description' => null, 'parent_id' => $root, 'active' => true,
        ])->assertCreated()->json('data.id');

        $this->patchJson("/catalogue/categories/{$root}", [
            'name' => 'Beverages', 'description' => null, 'parent_id' => $child, 'active' => true,
        ])->assertConflict()->assertJsonPath('code', 'category_cycle');
        $this->assertDatabaseHas('categories', ['id' => $root, 'parent_id' => null]);
    }

    public function test_service_tracking_and_posted_tracking_changes_are_guarded(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $service = $this->itemPayload([
            'type' => 'service', 'name' => 'Installation',
            'defaults' => array_replace($this->defaults(), ['tracking_mode' => 'quantity']),
            'variants' => [$this->variant('SERVICE-INSTALL')],
        ]);
        $this->actingAs($officer)->postJson('/catalogue/items', $service)
            ->assertConflict()->assertJsonPath('code', 'invalid_service_tracking');

        $created = $this->postJson('/catalogue/items', $this->itemPayload())->assertCreated();
        $variant = $created->json('data.variants.0.id');
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main']);
        DB::table('opening_stock')->insert([
            'location_id' => $location, 'item_variant_id' => $variant, 'sku' => 'TEA-500', 'name' => 'Ceylon Tea',
            'quantity' => 1, 'available_quantity' => 1, 'unit_cost_minor' => 800,
            'selling_price_minor' => 1200, 'inventory_start_date' => '2026-12-01', 'currency' => 'LKR',
            'valuation_method' => 'fifo', 'posted_by' => $officer->id, 'posted_at' => now(),
        ]);

        $this->patchJson("/catalogue/variants/{$variant}", ['tracking_mode' => 'serialized'])
            ->assertConflict()->assertJsonPath('code', 'tracking_mode_locked');
        $this->assertDatabaseHas('item_variants', ['id' => $variant, 'tracking_mode' => 'quantity']);
    }

    public function test_deactivation_preserves_identity_and_blocks_new_resolution_and_stock(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        $created = $this->actingAs($admin)->postJson('/catalogue/items', $this->itemPayload())->assertCreated();
        $item = $created->json('data.id');
        $variant = $created->json('data.variants.0.id');
        $this->patchJson("/catalogue/items/{$item}/status", ['active' => false, 'reason' => 'Discontinued'])
            ->assertOk()->assertJsonPath('data.active', 0);

        $this->getJson('/catalogue/barcodes/resolve?value=04791234567890')->assertNotFound();
        $this->assertDatabaseHas('item_variants', ['id' => $variant, 'sku' => 'TEA-500']);
        DB::table('business_settings')->where('id', 1)->update(['currency' => 'LKR', 'inventory_start_date' => '2026-12-01']);
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main']);
        $this->postJson('/setup/opening-stock', [
            'location_id' => $location, 'item_variant_id' => $variant, 'sku' => 'TEA-500', 'name' => 'Ceylon Tea',
            'quantity' => 2, 'unit_cost_minor' => 800, 'selling_price_minor' => 1200,
        ])->assertConflict();
        $this->assertDatabaseCount('opening_stock', 0);
    }

    public function test_permissions_are_enforced_and_purchase_prices_are_redacted(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        $this->actingAs($admin)->postJson('/catalogue/items', $this->itemPayload())->assertCreated();

        $cashier = $this->userWithRole(RoleCode::Cashier);
        $this->actingAs($cashier)->getJson('/catalogue/items')->assertForbidden();
        $this->postJson('/catalogue/items', $this->itemPayload(['name' => 'Denied']))->assertForbidden();

        $auditor = $this->userWithRole(RoleCode::Auditor);
        $auditorRole = DB::table('roles')->where('code', RoleCode::Auditor->value)->value('id');
        $viewPermission = DB::table('permissions')->where('code', PermissionCode::CatalogueView->value)->value('id');
        DB::table('role_permissions')->insert(['role_id' => $auditorRole, 'permission_id' => $viewPermission]);
        $this->actingAs($auditor)->getJson('/catalogue/items')
            ->assertOk()->assertJsonMissingPath('data.0.variants.0.purchase_price_minor');
        $this->postJson('/catalogue/items', $this->itemPayload(['name' => 'Still denied']))->assertForbidden();
    }

    public function test_inactive_barcode_can_be_reassigned_but_only_the_active_owner_resolves(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $first = $this->actingAs($officer)->postJson('/catalogue/items', $this->itemPayload())->assertCreated();
        $identifier = $first->json('data.variants.0.identifiers.0.id');
        $this->patchJson("/catalogue/identifiers/{$identifier}", [
            'type' => 'barcode', 'value' => '04791234567890', 'active' => false,
        ])->assertOk()->assertJsonPath('data.active', 0);

        $second = $this->postJson('/catalogue/items', $this->itemPayload([
            'name' => 'Replacement Tea',
            'variants' => [$this->variant('TEA-REPLACEMENT', [], '04791234567890')],
        ]))->assertCreated();
        $this->getJson('/catalogue/barcodes/resolve?value=04791234567890')
            ->assertOk()->assertJsonPath('data.variant_id', $second->json('data.variants.0.id'));
        $this->assertDatabaseHas('item_identifiers', ['id' => $identifier, 'active' => false, 'active_lookup_key' => null]);
    }

    public function test_image_policy_upload_private_read_and_removal_are_enforced(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole(RoleCode::Administrator);
        $created = $this->actingAs($admin)->postJson('/catalogue/items', $this->itemPayload())->assertCreated();
        $variant = $created->json('data.variants.0.id');
        $this->patchJson('/catalogue/settings', [
            'max_images_per_variant' => 1,
            'max_image_bytes' => 200000,
            'accepted_image_mime_types' => ['image/jpeg'],
        ])->assertOk()->assertJsonPath('data.max_images_per_variant', 1);

        $this->post("/catalogue/variants/{$variant}/images", [
            'image' => UploadedFile::fake()->create('not-an-image.txt', 1, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('image');
        $uploaded = $this->post("/catalogue/variants/{$variant}/images", [
            'image' => UploadedFile::fake()->image('tea.jpg', 100, 100),
            'alt_text' => 'Tea package',
            'sort_order' => 1,
        ], ['Accept' => 'application/json'])->assertCreated();
        $image = $uploaded->json('data.id');
        $this->get("/catalogue/images/{$image}/content")->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->post("/catalogue/variants/{$variant}/images", [
            'image' => UploadedFile::fake()->image('second.jpg', 100, 100),
        ], ['Accept' => 'application/json'])->assertConflict()->assertJsonPath('code', 'image_limit_reached');

        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $this->actingAs($officer)->patchJson('/catalogue/settings', [
            'max_images_per_variant' => 2,
            'max_image_bytes' => 200000,
            'accepted_image_mime_types' => ['image/jpeg'],
        ])->assertForbidden();
        $this->actingAs($admin)->deleteJson("/catalogue/images/{$image}")->assertNoContent();
        $this->assertDatabaseMissing('product_images', ['id' => $image]);
        $this->assertDatabaseHas('catalogue_audit_events', ['action' => 'image_removed', 'subject_id' => $image]);
    }

    public function test_preferred_supplier_reference_is_maintained_and_protected_while_in_use(): void
    {
        $officer = $this->userWithRole(RoleCode::InventoryOfficer);
        $supplier = $this->actingAs($officer)->postJson('/catalogue/suppliers', [
            'code' => 'SUP-01', 'name' => 'Tea Supplier', 'active' => true,
        ])->assertCreated()->json('data.id');
        $defaults = array_replace($this->defaults(), ['preferred_supplier_id' => $supplier]);
        $this->postJson('/catalogue/items', $this->itemPayload(['defaults' => $defaults]))
            ->assertCreated()->assertJsonPath('data.defaults.preferred_supplier_id', $supplier);

        $this->patchJson("/catalogue/suppliers/{$supplier}/status", [
            'active' => false, 'reason' => 'Attempt while referenced',
        ])->assertConflict()->assertJsonPath('code', 'reference_in_use');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier, 'active' => true]);
    }

    public function test_catalogue_page_bootstraps_active_suppliers_for_the_editor(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        DB::table('suppliers')->insert([
            'code' => 'ACTIVE-SUP', 'name' => 'Active Supplier', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('suppliers')->insert([
            'code' => 'INACTIVE-SUP', 'name' => 'Inactive Supplier', 'active' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin)->withoutVite()->get('/catalogue')
            ->assertOk()
            ->assertSee('Active Supplier')
            ->assertSee('"active":true', false)
            ->assertDontSee('Inactive Supplier');
    }

    private function itemPayload(array $overrides = []): array
    {
        return array_replace([
            'type' => 'goods',
            'name' => 'Ceylon Tea',
            'description' => 'Retail tea pack',
            'category_id' => DB::table('categories')->where('root_name_key', 'legacy imports')->value('id'),
            'brand_id' => null,
            'unit_id' => DB::table('units')->where('code', 'EA')->value('id'),
            'defaults' => $this->defaults(),
            'attributes' => [],
            'variants' => [$this->variant('TEA-500', [], '04791234567890')],
            'active' => true,
        ], $overrides);
    }

    private function defaults(): array
    {
        return [
            'sales_price_minor' => 1200,
            'purchase_price_minor' => 800,
            'tax_code' => 'NO_TAX',
            'tracking_mode' => 'quantity',
            'reorder_level' => '5.000000',
            'preferred_supplier_id' => null,
            'returnable' => true,
            'warranty_duration_days' => null,
        ];
    }

    private function variant(string $sku, array $attributes = [], ?string $barcode = null): array
    {
        return [
            'sku' => $sku,
            'attributes' => $attributes,
            'identifiers' => $barcode === null ? [] : [['type' => 'barcode', 'value' => $barcode, 'active' => true]],
            'active' => true,
        ];
    }

    private function userWithRole(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);

        return $user;
    }
}
