<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_routes_guests_to_sign_in_and_keeps_the_marketing_page_separate(): void
    {
        $this->get('/')->assertRedirect('/login');

        $this->withoutVite()->get('/about')
            ->assertOk()
            ->assertSee('Retail point of sale')
            ->assertSee('id="plans"', false);
    }

    public function test_health_endpoint_is_available(): void
    {
        $this->get('/up')->assertOk();
    }
}
