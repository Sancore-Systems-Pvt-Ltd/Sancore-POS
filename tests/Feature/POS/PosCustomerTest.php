<?php

namespace Tests\Feature\POS;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** Counter customer registration, lookup by name or mobile, purchase history and receipts that name the customer. */
final class PosCustomerTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_cashier_registers_a_customer_once_per_mobile_number(): void
    {
        $f = $this->shop();
        $created = $this->actingAs($f['cashier'])->postJson('/pos/customers', ['name' => 'Kamala Silva', 'phone' => '+94 77 123 4567'])
            ->assertCreated()->json('data');
        $this->assertSame('Kamala Silva', $created['display_name']);
        $this->assertSame('+94 77 123 4567', $created['phone']);
        $this->assertMatchesRegularExpression('/^C-\d{6}$/', $created['account_number']);
        $this->assertDatabaseHas('party_audit_events', ['action' => 'customer_created', 'actor_id' => $f['cashier']->id]);

        // The same number written the local way belongs to the same person.
        $this->actingAs($f['cashier2'])->postJson('/pos/customers', ['name' => 'K. Silva', 'phone' => '077-123 4567'])
            ->assertStatus(409)->assertJsonPath('code', 'customer_phone_exists');
        $this->actingAs($f['cashier'])->postJson('/pos/customers', ['name' => 'Short Number', 'phone' => '12345'])
            ->assertStatus(409)->assertJsonPath('code', 'customer_phone_invalid');
        $this->actingAs($f['cashier'])->postJson('/pos/customers', ['name' => 'Bad', 'phone' => 'call me'])->assertUnprocessable();

        // A shared name is fine when the mobile number differs.
        $this->actingAs($f['cashier'])->postJson('/pos/customers', ['name' => 'Kamala Silva', 'phone' => '0719876543'])->assertCreated();
        $this->actingAs($f['auditor'])->postJson('/pos/customers', ['name' => 'Nope', 'phone' => '0701111111'])->assertForbidden();
    }

    public function test_search_by_name_or_mobile_and_see_receipts_with_the_customer_on_them(): void
    {
        $f = $this->shop();
        $customer = $this->actingAs($f['cashier'])->postJson('/pos/customers', ['name' => 'Ruwani Fernando', 'phone' => '0771234567'])->json('data');

        $find = fn (string $term): array => collect($this->actingAs($f['cashier'])->getJson('/pos/customers?q='.urlencode($term))->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertSame([$customer['id']], $find('ruwani'));
        $this->assertSame([$customer['id']], $find('+94 77 123 4567'));
        $this->assertSame([$customer['id']], $find('4567'));
        $this->assertSame([], $find('0779999999'));

        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['mouse'], '1', 150000, ['customer_id' => $customer['id']]);
        $this->cashSale($f, $session, $f['keyboard'], '1', 450000);

        $this->actingAs($f['cashier'])->get('/pos/receipts/'.$sale['invoice_id'])->assertOk()
            ->assertSee('Ruwani Fernando')->assertSee('Tel: 0771234567');

        $this->actingAs($f['cashier'])->get('/customers')->assertOk()->assertSee('Ruwani Fernando');
        $this->actingAs($f['cashier'])->get('/customers?q=0771234567')->assertOk()->assertSee('Ruwani Fernando')->assertDontSee('Nimal Perera');
        $history = $this->actingAs($f['cashier'])->get('/customers/'.$customer['id'])->assertOk()
            ->assertSee($sale['invoice_number'])->assertSee('Wireless mouse')->assertDontSee('USB keyboard');
        $this->assertSame(1, (int) DB::table('sales_invoices')->where('customer_id', $customer['id'])->count());
        $history->assertSee('Receipt');

        $this->actingAs($f['cashier'])->get('/customers/999999')->assertNotFound();
        $this->actingAs($f['inventory'])->get('/customers')->assertForbidden();
    }
}
