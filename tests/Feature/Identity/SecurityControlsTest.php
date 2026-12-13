<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\TwoFactorService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

final class SecurityControlsTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_nfr10_password_reset_token_expires_after_15_minutes(): void
    {
        $this->assertSame(15, config('auth.passwords.users.expire'));
        $user = User::factory()->create();
        $token = Password::broker()->createToken($user);

        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(16)]);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'A-new-secure-password-123!',
            'password_confirmation' => 'A-new-secure-password-123!',
        ])->assertSessionHasErrors('email');
    }

    public function test_nfr10_admin_two_factor_setup_challenge_recovery_and_disable(): void
    {
        $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $twoFactor = app(TwoFactorService::class);

        $this->actingAs($admin)->withoutVite()->get('/identity/two-factor')->assertOk();
        $secret = session('two_factor_setup_secret');
        $this->assertIsString($secret);

        $this->post('/identity/two-factor/enable', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/identity/two-factor/enable', ['code' => $twoFactor->currentCode($secret)])
            ->assertRedirect(route('identity.two-factor.show'));
        $recoveryCodes = session('two_factor_recovery_codes');
        $this->assertCount(8, $recoveryCodes);
        $this->assertNotNull($admin->fresh()->two_factor_confirmed_at);

        // Sign out and sign back in: must pass 2FA challenge.
        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => $recoveryCodes[0]])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);

        // Recovery code is single-use.
        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->post('/two-factor-challenge', ['code' => $recoveryCodes[0]])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => $twoFactor->currentCode($secret)])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);

        $this->delete('/identity/two-factor', ['password' => 'password'])
            ->assertRedirect(route('identity.two-factor.show'));
        $this->assertNull($admin->fresh()->two_factor_confirmed_at);
    }

    public function test_nfr12_idle_session_expires_after_15_minutes_without_discarding_held_cart(): void
    {
        $f = $this->shop();
        $this->post('/login', ['email' => $f['cashier']->email, 'password' => 'password'])->assertRedirect('/sample-sales');
        $sessionId = session('identity_auth_session_id');

        $cartId = (int) $this->postJson('/pos/carts', [
            'register_id' => $f['register'],
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
        ])->assertCreated()->json('data.cart_id');

        // Simulate 16 minutes of inactivity.
        DB::table('auth_sessions')->where('id', $sessionId)->update(['last_activity_at' => now()->subMinutes(16)]);
        $this->getJson('/pos/carts')->assertUnauthorized();
        $this->assertGuest();

        // Failed reauthentication does not discard the held cart.
        $this->post('/login', ['email' => $f['cashier']->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        // Successful reauthentication can recall the held cart.
        $this->post('/login', ['email' => $f['cashier']->email, 'password' => 'password'])->assertRedirect('/sample-sales');
        $this->getJson("/pos/carts/{$cartId}")->assertOk();
    }

    public function test_nfr14_customer_pii_anonymization_preserves_financial_and_audit_evidence(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['mouse'], '1', 150000, ['customer_id' => $f['business']]);
        $admin = $this->shopUser(RoleCode::Administrator);

        $this->actingAs($f['cashier'])->postJson("/parties/customers/{$f['business']}/anonymize", [
            'reason' => 'Retention period elapsed',
        ])->assertForbidden();

        $this->actingAs($admin)->postJson("/parties/customers/{$f['business']}/anonymize", [
            'reason' => 'Retention period elapsed',
        ])->assertOk();

        $partyId = (int) DB::table('customers')->where('id', $f['business'])->value('party_id');
        $this->assertDatabaseHas('parties', ['id' => $partyId, 'display_name' => 'Anonymized Customer #'.$partyId, 'active' => false]);
        $this->assertDatabaseHas('party_addresses', ['party_id' => $partyId, 'line_1' => 'Redacted']);
        $this->assertDatabaseHas('sales_invoices', ['id' => $sale['invoice_id'], 'total_minor' => 150000]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'customer_anonymized', 'subject_id' => $f['business']]);
    }
}
