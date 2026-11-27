<?php

namespace Tests\Feature;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class BusinessRuleExceptionTest extends TestCase
{
    public function test_business_conflict_is_safe_json_and_is_not_reported(): void
    {
        Exceptions::fake();
        Route::get('/test-business-conflict', fn () => throw new BusinessRuleException('This operation is already posted.'));

        $this->getJson('/test-business-conflict')
            ->assertConflict()
            ->assertExactJson([
                'message' => 'This operation is already posted.',
                'code' => 'business_rule_violation',
            ]);

        Exceptions::assertNothingReported();
    }

    public function test_business_conflict_has_an_escaped_blade_message(): void
    {
        Route::middleware('web')
            ->get('/test-business-conflict', fn () => throw new BusinessRuleException('Cannot post <document>.'));

        $this->withoutVite()
            ->get('/test-business-conflict')
            ->assertConflict()
            ->assertSee('Cannot post <document>.')
            ->assertDontSee('<document>', false);
    }

    public function test_unexpected_exception_uses_laravels_generic_json_response(): void
    {
        Exceptions::fake();
        Route::get('/test-unexpected-error', fn () => throw new RuntimeException('Internal diagnostic'));

        $this->getJson('/test-unexpected-error')
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Server Error']);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_database_error_reporting_omits_sql_and_connection_details(): void
    {
        Log::shouldReceive('error')->once()->with('Database operation failed.', [
            'exception_type' => PDOException::class,
            'sqlstate' => null,
        ]);

        Route::get('/test-database-error', fn () => throw new PDOException('Internal database diagnostic'));

        $this->getJson('/test-database-error')
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Server Error']);
    }
}
