<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->withoutVite()
            ->get('/')
            ->assertOk()
            ->assertSee('Retail point of sale')
            ->assertSee('id="plans"', false)
            ->assertDontSee('React Test')
            ->assertSee('name="csrf-token"', false);
    }

    public function test_health_endpoint_is_available(): void
    {
        $this->get('/up')->assertOk();
    }
}
