<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Purchasing\Actions\GoodsReceiptWriter;
use App\Domain\Purchasing\Actions\ReceiptPoster;
use App\Shared\Services\OperationsAudit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-18 (FR-ADM-01 to FR-ADM-07, NFR-13, NFR-20): documents, attachments, audit, periods and notifications. */
final class AdministrationAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at18_audit_log_is_unified_read_only_and_never_stores_credentials(): void
    {
        $f = $this->shop();
        $f['cashier']->forceFill(['email' => 'cashier@at18.test'])->save();

        // A failed sign-in is audited with the account identity only.
        $this->post('/login', ['email' => 'CASHIER@at18.test', 'password' => 'wrong-password-123'])->assertSessionHasErrors('email');
        $failed = DB::table('identity_audit_events')->where('action', 'authentication_failed')->first();
        $this->assertNotNull($failed);
        $this->assertSame($f['cashier']->id, (int) $failed->subject_user_id);
        $this->assertStringNotContainsString('wrong-password-123', (string) $failed->details);

        // Secret-looking keys are redacted on write, however deeply nested.
        app(OperationsAudit::class)->record($f['manager']->id, 'ADM', 'configuration_changed', 'business_settings', 1, [
            'reason' => 'Rotated printer key', 'before' => ['receipt_footer' => 'Old'], 'after' => ['receipt_footer' => 'New'],
            'password' => 'hunter2', 'integration' => ['api_key' => 'sk-live-123', 'host' => 'printer.local'],
        ]);
        $event = DB::table('operations_audit_events')->where('action', 'configuration_changed')->first();
        $this->assertStringNotContainsString('hunter2', (string) $event->details);
        $this->assertStringNotContainsString('sk-live-123', (string) $event->details);
        $this->assertStringContainsString('printer.local', (string) $event->details);

        // One read-only log across modules: posting events and identity events together.
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['mouse'], '1', 150000);
        $this->actingAs($f['auditor'])->get('/audit')->assertOk()
            ->assertSee('Authentication failed')->assertSee('Configuration changed')->assertSee('Identity and access');
        $this->get('/audit?module=IAM')->assertOk()->assertSee('Authentication failed')->assertDontSee('Rotated printer key');
        $this->getJson('/audit?action=configuration_changed')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reason', 'Rotated printer key')->assertJsonPath('data.0.details.password', '[redacted]');
        $this->get("/audit/operations_audit_events/{$event->id}")->assertOk()
            ->assertSee('Before and after')->assertSee('Old')->assertSee('New')->assertSee('[redacted]')->assertDontSee('hunter2');

        // Only audit viewers may read it.
        $this->actingAs($f['cashier'])->get('/audit')->assertForbidden();
        $this->actingAs($f['manager'])->get('/audit')->assertForbidden();

        // NFR-20: audit evidence is append-only at the database level.
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = DB::table('operations_audit_events')->where('id', $event->id);
                $operation === 'update' ? $query->update(['action' => 'tampered']) : $query->delete();
                $this->fail("Audit {$operation} was allowed.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('operations_audit_events', ['id' => $event->id, 'action' => 'configuration_changed']);
    }

    public function test_at18_only_an_administrator_reopens_a_closed_period_with_a_reason(): void
    {
        $f = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $january = $this->actingAs($f['accounts'])->postJson('/valuation/periods', [
            'name' => 'January 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31',
        ])->assertCreated()->json('data.reporting_period_id');
        $february = $this->postJson('/valuation/periods', ['starts_on' => '2026-02-01', 'ends_on' => '2026-02-28'])
            ->assertCreated()->json('data.reporting_period_id');
        $this->postJson("/valuation/periods/{$january}/close", ['note' => 'January reviewed'])->assertOk();
        $this->postJson("/valuation/periods/{$february}/close", ['note' => 'February reviewed'])->assertOk();

        // FR-ADM-05: closed periods block backdated money postings as well as stock.
        $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['bank'],
            'location_id' => $f['location'], 'amount_minor' => 10000, 'external_reference' => 'BANK-JAN', 'effective_date' => '2026-01-15',
        ])->assertConflict()->assertJsonPath('code', 'closed_period_posting');
        $this->postJson('/billing/payments', [
            'supplier_id' => $f['supplier'], 'payment_date' => '2026-02-10', 'method' => 'bank_transfer',
            'account' => 'Main bank', 'reference' => 'FEB-PAY', 'amount_minor' => 10000, 'allocations' => [],
        ])->assertConflict()->assertJsonPath('code', 'closed_period_posting');

        // Period managers cannot reopen; administrators must give a reason and reopen in reverse order.
        $this->postJson("/valuation/periods/{$january}/reopen", ['reason' => 'Late invoice'])->assertForbidden();
        $this->actingAs($admin)->postJson("/valuation/periods/{$january}/reopen", ['reason' => ''])->assertUnprocessable();
        $this->postJson("/valuation/periods/{$january}/reopen", ['reason' => 'Late invoice'])
            ->assertConflict()->assertJsonPath('code', 'later_period_closed');
        $this->postJson("/valuation/periods/{$february}/reopen", ['reason' => 'Supplier credit dated February'])->assertOk();
        $this->postJson("/valuation/periods/{$january}/reopen", ['reason' => 'Late delivery paperwork found'])->assertOk();
        $this->postJson("/valuation/periods/{$january}/reopen", ['reason' => 'again'])
            ->assertConflict()->assertJsonPath('code', 'period_not_closed');
        $this->assertDatabaseHas('reporting_periods', [
            'id' => $january, 'status' => 'open', 'reopened_by' => $admin->id, 'reopen_reason' => 'Late delivery paperwork found',
            'reopen_count' => 1, 'revaluation_required' => true,
        ]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'reporting_period_reopened', 'subject_id' => $january]);
        $this->get('/valuation/periods')->assertOk()->assertSee('Figures provisional')->assertSee('Late delivery paperwork found');
        $this->get('/valuation')->assertOk()->assertSee('Reopened period');

        // The correction can now be posted and the period closed again, recording the changed closing value.
        $receipt = app(GoodsReceiptWriter::class)->create($f['inventory'], [
            'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'], 'receipt_date' => '2026-01-20',
            'standalone_reason' => 'Late paperwork', 'lines' => [['item_variant_id' => $f['mouse'], 'sellable_quantity' => '1', 'unit_cost_minor' => 100000]],
        ]);
        app(ReceiptPoster::class)->post($f['inventory'], $receipt, (string) Str::uuid());
        $this->actingAs($f['accounts'])->postJson("/valuation/periods/{$january}/close", ['note' => 'Re-closed after late receipt'])
            ->assertOk()->assertJsonPath('data.reconciliation.closing', 65100000);
        $this->assertDatabaseHas('reporting_periods', ['id' => $january, 'status' => 'closed', 'revaluation_required' => false]);
        $reclose = json_decode((string) DB::table('operations_audit_events')->where('action', 'reporting_period_closed')
            ->where('subject_id', $january)->latest('id')->value('details'), true);
        $this->assertSame(['closing_value_minor' => 65000000], $reclose['before']);
        $this->assertSame(['closing_value_minor' => 65100000], $reclose['after']);
    }

    public function test_at18_attachments_follow_parent_permissions_and_limits_and_never_reverse_postings(): void
    {
        Storage::fake('local');
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['mouse'], '2', 300000);
        $invoice = (int) $sale['invoice_id'];

        $upload = fn (string $name, int $kb, string $mime) => UploadedFile::fake()->create($name, $kb, $mime);
        $id = $this->actingAs($f['manager'])->post('/attachments', [
            'parent_type' => 'sales_invoice', 'parent_id' => $invoice, 'description' => 'Signed delivery note',
            'file' => $upload('delivery-note.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.attachment_id');
        $stored = DB::table('attachments')->where('id', $id)->first();
        Storage::disk('local')->assertExists($stored->path);
        $this->assertStringStartsWith('attachments/sales_invoice/', $stored->path);
        $this->assertSame(64, strlen($stored->sha256));
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'attachment_added', 'subject_type' => 'sales_invoice', 'subject_id' => $invoice]);

        // Reading follows the parent's permission and location; downloads are never rendered inline.
        $this->actingAs($f['manager2'])->get("/attachments/{$id}")->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload('delivery-note.pdf');
        $this->actingAs($f['cashier'])->get("/attachments/{$id}")->assertForbidden();
        $this->actingAs($f['cashier'])->post('/attachments', [
            'parent_type' => 'sales_invoice', 'parent_id' => $invoice, 'file' => $upload('x.pdf', 5, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($f['manager'])->get("/sales/invoices/{$invoice}")->assertOk()->assertSee('delivery-note.pdf')->assertSee('Signed delivery note');

        // Type and size limits are enforced from the business settings.
        $this->actingAs($f['manager'])->post('/attachments', [
            'parent_type' => 'sales_invoice', 'parent_id' => $invoice, 'file' => $upload('shell.php', 1, 'text/x-php'),
        ], ['Accept' => 'application/json'])->assertConflict()->assertJsonPath('code', 'attachment_type_not_allowed');
        DB::table('business_settings')->where('id', 1)->update(['attachment_max_kb' => 10]);
        $this->post('/attachments', [
            'parent_type' => 'sales_invoice', 'parent_id' => $invoice, 'file' => $upload('big.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post('/attachments', [
            'parent_type' => 'sales_invoice', 'parent_id' => 999999, 'file' => $upload('a.pdf', 1, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertNotFound();

        // Parties use the party permissions.
        $party = (int) DB::table('customers')->where('id', $f['business'])->value('party_id');
        $this->actingAs($f['accounts'])->post('/attachments', [
            'parent_type' => 'party', 'parent_id' => $party, 'file' => $upload('trade-licence.png', 5, 'image/png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($f['inventory'])->post('/attachments', [
            'parent_type' => 'party', 'parent_id' => $party, 'file' => $upload('a.png', 5, 'image/png'),
        ], ['Accept' => 'application/json'])->assertForbidden();

        // FR-ADM-07: removing an attachment needs a reason and never touches the transaction.
        $before = $this->postingSnapshot($invoice);
        $this->actingAs($f['manager'])->deleteJson("/attachments/{$id}", ['reason' => ''])->assertUnprocessable();
        $this->deleteJson("/attachments/{$id}", ['reason' => 'Uploaded to the wrong invoice'])->assertOk();
        $this->deleteJson("/attachments/{$id}", ['reason' => 'again'])->assertConflict()->assertJsonPath('code', 'attachment_already_removed');
        $this->assertSame($before, $this->postingSnapshot($invoice));
        $this->assertDatabaseHas('attachments', ['id' => $id, 'removed_by' => $f['manager']->id, 'removal_reason' => 'Uploaded to the wrong invoice']);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'attachment_removed', 'subject_id' => $invoice]);
        $this->get("/attachments/{$id}")->assertNotFound();
        Storage::disk('local')->assertExists($stored->path);
    }

    public function test_at18_a4_invoice_shows_business_document_lines_taxes_tenders_and_balance(): void
    {
        $f = $this->shop();
        DB::table('business_settings')->where('id', 1)->update([
            'address' => '12 Main Street, Colombo 01', 'tax_reference' => 'VAT-114455667', 'phone' => '011 222 3333',
            'document_footer' => 'Goods once sold are returnable within 30 days.',
        ]);
        $session = $this->openSession($f['cashier'], $f['register']);
        $creditApproval = $this->approve($f['cashier'], $f['manager'], PermissionCode::CreditSalesPost->value, $f['register'], 300000);
        $sale = $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'customer_id' => $f['business'], 'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 150000, 'tendered_minor' => 150000]],
            'credit_minor' => 300000, 'credit_approval_id' => $creditApproval,
        ])->assertOk()->json('data');
        $invoice = DB::table('sales_invoices')->where('id', $sale['invoice_id'])->first();
        $before = $this->postingSnapshot((int) $invoice->id);

        $this->actingAs($f['manager'])->get("/sales/invoices/{$invoice->id}")->assertOk()
            ->assertSee('SanCore Computers')->assertSee('12 Main Street, Colombo 01')->assertSee('VAT-114455667')
            ->assertSee($invoice->number)->assertSee('Lanka Traders (Pvt) Ltd')->assertSee('C-LT-001')->assertSee('42 Galle Road')
            ->assertSee('KBD-USB')->assertSee('USB keyboard')->assertSeeInOrder(['Unit price', 'Discount', 'Tax', 'Amount'])
            ->assertSee('Cash')->assertSee('Amount due')->assertSee('3,000.00')->assertSee('4,500.00')
            ->assertSee('Goods once sold are returnable within 30 days.')->assertSee('Print A4 invoice');
        // Rendering the document posts nothing and records no receipt print.
        $this->assertSame($before, $this->postingSnapshot((int) $invoice->id));
        $this->assertDatabaseMissing('receipt_print_events', ['sales_invoice_id' => $invoice->id]);

        $this->actingAs($f['cashier'])->get("/sales/invoices/{$invoice->id}")->assertForbidden();
        $other = DB::table('locations')->insertGetId(['code' => 'KDY', 'name' => 'Kandy', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('location_staff')->where('user_id', $f['manager2']->id)->update(['location_id' => $other]);
        $this->actingAs($f['manager2'])->get("/sales/invoices/{$invoice->id}")->assertForbidden();
    }

    public function test_at18_notifications_are_scoped_link_to_their_source_and_clear_when_resolved(): void
    {
        $f = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        DB::table('item_variants')->where('id', $f['mouse'])->update(['reorder_level' => '25.000000']);
        $this->approve($f['cashier'], $f['manager2'], PermissionCode::DiscountsApply->value, $f['register'], 5000);
        $this->actingAs($f['cashier'])->post('/approvals', [
            'permission' => PermissionCode::DiscountsApply->value, 'register_id' => $f['register'], 'amount_minor' => 7500, 'reason' => 'Loyal customer',
        ])->assertRedirect();

        // An overdue credit invoice.
        $session = $this->openSession($f['cashier'], $f['register']);
        $credit = $this->approve($f['cashier'], $f['manager'], PermissionCode::CreditSalesPost->value, $f['register'], 150000);
        $sale = $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'customer_id' => $f['business'], 'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'credit_minor' => 150000, 'credit_approval_id' => $credit,
        ])->assertOk()->json('data');
        DB::table('sales_invoices')->where('id', $sale['invoice_id'])->update(['due_date' => now()->subDays(3)->toDateString()]);
        $number = DB::table('sales_invoices')->where('id', $sale['invoice_id'])->value('number');

        DB::table('failed_jobs')->insert([
            'uuid' => $uuid = (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\NightlyBackup', 'attempts' => 3]),
            'exception' => "RuntimeException: Backup target unreachable\n#0 stack", 'failed_at' => now(),
        ]);

        $this->actingAs($f['manager'])->get('/notifications')->assertOk()
            ->assertSee('Low stock: MSE-WL')->assertSee(route('inventory.items.show', ['variant' => $f['mouse'], 'location_id' => $f['location']]), false)
            ->assertSee('Approval requested')->assertSee('Loyal customer')
            ->assertSee("Overdue invoice {$number}")->assertSee(route('sales.invoices.show', $sale['invoice_id']), false)
            ->assertDontSee('Background job failed');
        $this->actingAs($f['cashier'])->get('/notifications')->assertOk()
            ->assertDontSee('Low stock')->assertDontSee('Approval requested')->assertDontSee('Background job failed');
        $this->actingAs($admin)->get('/notifications')->assertOk()->assertSee('Background job failed: App\\Jobs\\NightlyBackup', false);
        $this->get("/notifications/failed-jobs/{$uuid}")->assertOk()->assertSee('Backup target unreachable')->assertSee("queue:retry {$uuid}");
        $this->actingAs($f['manager'])->get("/notifications/failed-jobs/{$uuid}")->assertForbidden();

        // Resolving the condition clears the notification.
        DB::table('item_variants')->where('id', $f['mouse'])->update(['reorder_level' => '0.000000']);
        $collection = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['bank'],
            'location_id' => $f['location'], 'amount_minor' => 150000, 'external_reference' => 'BANK-OVERDUE', 'effective_date' => now()->toDateString(),
            'allocations' => [['invoice_id' => $sale['invoice_id'], 'amount_minor' => 150000]],
        ])->assertCreated();
        $this->actingAs($f['manager'])->getJson('/notifications')->assertOk()
            ->assertJsonMissing(['title' => 'Low stock: MSE-WL Wireless mouse'])->assertJsonFragment(['title' => 'Low stock: LAP-14 Business laptop 14"'])->assertJsonMissing(['kind' => 'overdue_invoice'])
            ->assertJsonFragment(['kind' => 'approval']);
    }

    /** Stock, receivable and invoice state that attachments and documents must never change. */
    private function postingSnapshot(int $invoiceId): array
    {
        return [
            'movements' => DB::table('stock_movements')->count(),
            'receivables' => DB::table('customer_receivable_entries')->count(),
            'allocations' => DB::table('customer_receivable_allocations')->count(),
            'invoice' => (array) DB::table('sales_invoices')->where('id', $invoiceId)->first(['status', 'total_minor', 'receivable_entry_id']),
        ];
    }
}
