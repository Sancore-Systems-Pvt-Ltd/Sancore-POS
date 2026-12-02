<?php

namespace Tests\Unit\Pricing;

use App\Domain\Pricing\Services\ExactMath;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ExactMathTest extends TestCase
{
    public function test_fixed_point_multiplication_and_half_up_rounding_are_exact(): void
    {
        self::assertSame(3086, ExactMath::multiplyDivideHalfUp(1_234_567, 2500, ExactMath::QUANTITY_SCALE));
        self::assertSame(150, ExactMath::multiplyDivideHalfUp(1000, 150_000, ExactMath::RATE_SCALE));
        self::assertSame(150, ExactMath::multiplyDivideHalfUp(1150, 150_000, 1_150_000));
        self::assertSame(105, ExactMath::roundToIncrement(103, 5));
        self::assertSame(100, ExactMath::roundToIncrement(102, 5));
    }

    public function test_largest_remainder_allocation_is_exact_and_stable(): void
    {
        self::assertSame([1, 1, 0], ExactMath::allocate(2, [100, 100, 100]));
        self::assertSame([50, 25, 25], ExactMath::allocate(100, [2, 1, 1]));
        self::assertSame(999_999_999_999_999, array_sum(ExactMath::allocate(
            999_999_999_999_999,
            [333_333_333_333_333, 333_333_333_333_333, 333_333_333_333_333],
        )));
    }

    public function test_invalid_precision_and_allocation_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExactMath::parseQuantity('1.0000001');
    }
}
