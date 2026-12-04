<?php

namespace Tests\Feature\Billing;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SupplierBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_bill_posts_a_payable_without_posting_stock_and_duplicate_requires_resolution(): void
    {
        [$accounts, , $supplier] = $this->foundation();
        $bill = $this->recordExpenseBill($accounts, $supplier, 'INV-001', 1500);

        $this->actingAs($accounts)->postJson("/billing/bills/{$bill}/post")
            ->assertOk()->assertJsonPath('data.number', 'BIL-000001');
        $this->assertDatabaseHas('supplier_payable_entries', [
            'supplier_id' => $supplier, 'kind' => 'bill', 'direction' => 'credit', 'amount_minor' => 1500,
        ]);
        $this->assertDatabaseCount('stock_movements', 0);

        $duplicate = $this->recordExpenseBill($accounts, $supplier, ' inv  -  001 ', 700);
        $this->assertDatabaseHas('supplier_bills', ['id' => $duplicate, 'duplicate_of_id' => $bill]);
        $this->postJson("/billing/bills/{$duplicate}/post")
            ->assertConflict()->assertJsonPath('code', 'duplicate_bill_resolution_required');
        $this->postJson("/billing/bills/{$duplicate}/resolve", [
            'kind' => 'duplicate', 'reason' => 'Separate freight invoice confirmed by supplier',
        ])->assertOk();
        $this->postJson("/billing/bills/{$duplicate}/post")->assertOk();
        $this->assertDatabaseHas('supplier_billing_audit_events', [
            'action' => 'supplier_bill_duplicate_resolved', 'subject_id' => $duplicate,
        ]);
        $this->withoutVite()->get('/billing')->assertOk()
            ->assertSee('Supplier bills, payments and credits')->assertSee('INV-001');
    }

    public function test_receipt_mismatch_must_be_resolved_before_posting(): void
    {
        [$accounts, $purchasing, $supplier, $location, $variant] = $this->foundation();
        $receiptLine = $this->postedReceipt($purchasing, $supplier, $location, $variant, '1.000000', 500);
        $bill = $this->actingAs($accounts)->postJson('/billing/bills', [
            'supplier_id' => $supplier, 'supplier_invoice_number' => 'MATCH-01',
            'bill_date' => '2026-12-03', 'due_date' => '2026-12-31',
            'lines' => [[
                'line_type' => 'item', 'item_variant_id' => $variant, 'description' => 'Tea stock',
                'quantity' => '2', 'unit_rate_minor' => 550, 'goods_receipt_line_id' => $receiptLine,
            ]],
        ])->assertCreated()->json('data.supplier_bill_id');
        $this->assertDatabaseHas('supplier_bill_lines', ['supplier_bill_id' => $bill, 'match_status' => 'mismatch']);
        $this->postJson("/billing/bills/{$bill}/post")
            ->assertConflict()->assertJsonPath('code', 'bill_mismatch_resolution_required');
        $this->postJson("/billing/bills/{$bill}/resolve", [
            'kind' => 'mismatch', 'reason' => 'Approved quantity and price variance after receiving review',
        ])->assertOk();
        $movementCount = DB::table('stock_movements')->count();
        $this->postJson("/billing/bills/{$bill}/post")->assertOk();
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
    }

    public function test_payment_allocates_multiple_documents_retains_advance_and_reversal_reopens_bill(): void
    {
        [$accounts, , $supplier] = $this->foundation();
        $first = $this->postBill($accounts, $supplier, 'PAY-01', 1000);
        $second = $this->postBill($accounts, $supplier, 'PAY-02', 800);

        $payment = $this->actingAs($accounts)->postJson('/billing/payments', [
            'supplier_id' => $supplier, 'payment_date' => '2026-12-03', 'method' => 'bank_transfer',
            'account' => 'Main bank', 'reference' => 'TX-123', 'amount_minor' => 2000,
            'allocations' => [
                ['supplier_bill_id' => $first, 'amount_minor' => 1000],
                ['supplier_bill_id' => $second, 'amount_minor' => 500],
            ],
        ])->assertCreated()->json('data.supplier_payment_id');
        $this->assertDatabaseHas('supplier_payments', [
            'id' => $payment, 'allocated_minor' => 1500, 'advance_minor' => 500, 'status' => 'posted',
        ]);
        $this->assertDatabaseHas('supplier_payable_entries', [
            'source_type' => 'supplier_payment_advance', 'source_id' => $payment,
            'kind' => 'advance', 'amount_minor' => 500,
        ]);
        $this->postJson("/billing/payments/{$payment}/allocate-advance", [
            'supplier_bill_id' => $second, 'amount_minor' => 300, 'effective_date' => '2026-12-04',
        ])->assertOk();
        $this->assertDatabaseHas('supplier_payments', [
            'id' => $payment, 'allocated_minor' => 1800, 'advance_minor' => 200,
        ]);
        $this->postJson("/billing/payments/{$payment}/allocate-advance", [
            'supplier_bill_id' => $second, 'amount_minor' => 250, 'effective_date' => '2026-12-04',
        ])->assertConflict()->assertJsonPath('code', 'supplier_advance_exceeds_remaining');
        $this->getJson("/parties/suppliers/{$supplier}/statement?as_of=2026-12-04")
            ->assertOk()->assertJsonPath('data.balance_minor', -200)
            ->assertJsonPath('data.unused_credit_minor', 200);

        $correction = $this->postJson("/billing/settlements/payment/{$payment}/reverse", [
            'reason' => 'Bank transfer was rejected',
        ])->assertOk()->json('data.correction_id');
        $this->assertDatabaseHas('supplier_payments', ['id' => $payment, 'status' => 'reversed']);
        $this->assertDatabaseHas('supplier_billing_corrections', ['id' => $correction, 'source_type' => 'payment', 'source_id' => $payment]);
        $this->assertSame(0, DB::table('supplier_payable_allocations')
            ->where('credit_entry_id', DB::table('supplier_bills')->where('id', $first)->value('payable_entry_id'))
            ->whereNull('reversed_at')->count());
    }

    public function test_vendor_credit_cannot_be_reused_and_supplier_return_stock_is_separate(): void
    {
        [$accounts, $purchasing, $supplier, $location, $variant] = $this->foundation();
        $bill = $this->postBill($accounts, $supplier, 'CR-01', 1000);
        $receiptLine = $this->postedReceipt($purchasing, $supplier, $location, $variant, '2.000000', 500);

        $return = $this->actingAs($purchasing)->postJson('/billing/returns', [
            'supplier_id' => $supplier, 'location_id' => $location, 'return_date' => '2026-12-03',
            'dispatch_reference' => 'DSP-01', 'reason' => 'Damaged carton',
            'lines' => [[
                'goods_receipt_line_id' => $receiptLine, 'item_variant_id' => $variant,
                'quantity' => '1', 'condition' => 'sellable',
            ]],
        ])->assertCreated()->json('data.supplier_return_id');
        $manager = $this->userWithRole(RoleCode::StoreManager);
        $this->actingAs($manager)->postJson("/billing/returns/{$return}/dispatch")->assertOk();
        $this->assertDatabaseHas('stock_movements', [
            'source_type' => 'supplier_return', 'source_id' => $return, 'quantity' => '-1.000000',
        ]);
        $this->assertDatabaseCount('vendor_credits', 0);

        $credit = $this->actingAs($accounts)->postJson('/billing/credits', [
            'supplier_id' => $supplier, 'supplier_return_id' => $return,
            'supplier_reference' => 'CN-01', 'credit_date' => '2026-12-04', 'amount_minor' => 1000,
        ])->assertCreated()->json('data.vendor_credit_id');
        $this->postJson("/billing/credits/{$credit}/apply", [
            'supplier_bill_id' => $bill, 'amount_minor' => 700, 'effective_date' => '2026-12-04',
        ])->assertOk();
        $this->postJson("/billing/credits/{$credit}/apply", [
            'supplier_bill_id' => $bill, 'amount_minor' => 400, 'effective_date' => '2026-12-04',
        ])->assertConflict()->assertJsonPath('code', 'vendor_credit_exceeds_remaining');
        $this->postJson("/billing/credits/{$credit}/refund", [
            'refund_date' => '2026-12-05', 'method' => 'bank_transfer', 'account' => 'Main bank',
            'reference' => 'REF-01', 'amount_minor' => 300,
        ])->assertOk();
        $this->assertDatabaseHas('vendor_credits', ['id' => $credit, 'status' => 'used']);
    }

    public function test_purchasing_officer_cannot_post_a_supplier_bill(): void
    {
        [, $purchasing, $supplier] = $this->foundation();
        $bill = $this->recordExpenseBill($purchasing, $supplier, 'AUTH-01', 500);
        $this->actingAs($purchasing)->postJson("/billing/bills/{$bill}/post")->assertForbidden();
    }

    public function test_bill_supporting_files_are_private_and_authorized(): void
    {
        Storage::fake('local');
        [$accounts, $purchasing, $supplier] = $this->foundation();
        $bill = $this->recordExpenseBill($accounts, $supplier, 'FILE-01', 500);
        $attachment = $this->actingAs($accounts)->post("/billing/bills/{$bill}/attachments", [
            'attachment' => UploadedFile::fake()->create('supplier-invoice.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.attachment_id');
        $record = DB::table('supplier_bill_attachments')->where('id', $attachment)->first();
        Storage::disk('local')->assertExists($record->path);
        $this->get("/billing/attachments/{$attachment}")->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=supplier-invoice.pdf');
        $this->actingAs($purchasing)->post("/billing/bills/{$bill}/attachments", [
            'attachment' => UploadedFile::fake()->create('unauthorized.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    private function recordExpenseBill(User $actor, int $supplier, string $invoice, int $amount): int
    {
        return $this->actingAs($actor)->postJson('/billing/bills', [
            'supplier_id' => $supplier, 'supplier_invoice_number' => $invoice,
            'bill_date' => '2026-12-03', 'due_date' => '2026-12-31',
            'lines' => [[
                'line_type' => 'expense', 'expense_account' => 'Purchases', 'description' => 'Supplier charge',
                'quantity' => '1', 'unit_rate_minor' => $amount, 'tax_minor' => 0, 'adjustment_minor' => 0,
            ]],
        ])->assertCreated()->json('data.supplier_bill_id');
    }

    private function postBill(User $actor, int $supplier, string $invoice, int $amount): int
    {
        $bill = $this->recordExpenseBill($actor, $supplier, $invoice, $amount);
        $this->actingAs($actor)->postJson("/billing/bills/{$bill}/post")->assertOk();

        return $bill;
    }

    private function foundation(): array
    {
        DB::table('business_settings')->where('id', 1)->update(['currency' => 'LKR']);
        $location = DB::table('locations')->insertGetId([
            'code' => 'MAIN', 'name' => 'Main Warehouse', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $supplier = DB::table('suppliers')->insertGetId([
            'code' => 'SUP-BIL', 'name' => 'Billing Supplier', 'payment_terms_days' => 30, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => 'Billing Item', 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => 1000,
            'default_purchase_price_minor' => 500, 'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => 'quantity',
            'returnable' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => 'BIL-'.Str::upper(Str::random(6)), 'combination_key' => hash('sha256', Str::random()),
            'sales_price_minor' => 1000, 'purchase_price_minor' => 500, 'tax_code' => 'NO_TAX',
            'tracking_mode' => 'quantity', 'returnable' => true, 'is_default' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$this->userWithRole(RoleCode::AccountsOfficer), $this->userWithRole(RoleCode::PurchasingOfficer), $supplier, $location, $variant];
    }

    private function postedReceipt(User $actor, int $supplier, int $location, int $variant, string $quantity, int $cost): int
    {
        $receipt = DB::table('goods_receipts')->insertGetId([
            'number' => 'GRN-'.Str::upper(Str::random(8)), 'supplier_id' => $supplier,
            'destination_location_id' => $location, 'status' => 'posted', 'receipt_date' => '2026-12-03',
            'received_by' => $actor->id, 'posted_by' => $actor->id, 'posted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $line = DB::table('goods_receipt_lines')->insertGetId([
            'goods_receipt_id' => $receipt, 'item_variant_id' => $variant, 'line_number' => 1,
            'sellable_quantity' => $quantity, 'quarantined_quantity' => 0, 'damaged_quantity' => 0,
            'rejected_quantity' => 0, 'shortage_quantity' => 0, 'over_receipt_quantity' => 0,
            'unit_cost_minor' => $cost, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stock_movements')->insert([
            'location_id' => $location, 'item_variant_id' => $variant, 'quantity' => $quantity,
            'condition' => 'sellable', 'movement_kind' => 'receipt', 'source_type' => 'goods_receipt',
            'source_id' => $receipt, 'source_line_id' => $line, 'operator_id' => $actor->id,
            'effective_date' => '2026-12-03', 'created_at' => now(),
        ]);

        return $line;
    }

    private function userWithRole(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null, 'assigned_at' => now(),
        ]);

        return $user;
    }
}
