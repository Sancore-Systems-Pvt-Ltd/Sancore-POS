<?php

namespace App\Domain\Pricing\Services;

use InvalidArgumentException;

final class ExactMath
{
    public const RATE_SCALE = 1_000_000;

    public const QUANTITY_SCALE = 1_000_000;

    public static function parseQuantity(string|int $value): int
    {
        $text = trim((string) $value);
        if (! preg_match('/\A(\d+)(?:\.(\d{1,6}))?\z/', $text, $matches)) {
            throw new InvalidArgumentException('Quantity must be a non-negative decimal with at most six places.');
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 6, '0');
        if ($whole > 1_000_000) {
            throw new InvalidArgumentException('Quantity is outside the supported range.');
        }

        return ($whole * self::QUANTITY_SCALE) + (int) $fraction;
    }

    public static function formatQuantity(int $scaled): string
    {
        return sprintf('%d.%06d', intdiv($scaled, self::QUANTITY_SCALE), $scaled % self::QUANTITY_SCALE);
    }

    public static function percentageToRate(string|int $percent): int
    {
        $text = trim((string) $percent);
        if (! preg_match('/\A(\d{1,3})(?:\.(\d{1,4}))?\z/', $text, $matches)) {
            throw new InvalidArgumentException('Percentage must have at most four decimal places.');
        }
        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 4, '0');
        $rate = ($whole * 10_000) + $fraction;
        if ($rate > self::RATE_SCALE) {
            throw new InvalidArgumentException('Percentage cannot exceed 100%.');
        }

        return $rate;
    }

    public static function multiplyDivideHalfUp(int $left, int $right, int $denominator): int
    {
        [$quotient, $remainder] = self::multiplyDivideWithRemainder($left, $right, $denominator);

        return $quotient + ($remainder * 2 >= $denominator ? 1 : 0);
    }

    /** @return array{0:int,1:int} */
    public static function multiplyDivideWithRemainder(int $left, int $right, int $denominator): array
    {
        if ($left < 0 || $right < 0 || $denominator < 1) {
            throw new InvalidArgumentException('Exact multiplication accepts non-negative values and a positive denominator.');
        }
        if ($left === 0 || $right === 0) {
            return [0, 0];
        }

        // Binary long division avoids overflowing an intermediate left * right product.
        $bits = [];
        for ($remaining = $left; $remaining > 0; $remaining = intdiv($remaining, 2)) {
            $bits[] = $remaining % 2;
        }

        $quotient = 0;
        $remainder = 0;
        foreach (array_reverse($bits) as $bit) {
            if ($quotient > intdiv(PHP_INT_MAX, 2)) {
                throw new InvalidArgumentException('Calculated amount is outside the supported range.');
            }
            $quotient *= 2;
            $next = ($remainder * 2) + ($bit ? $right : 0);
            $quotient += intdiv($next, $denominator);
            $remainder = $next % $denominator;
        }

        return [$quotient, $remainder];
    }

    /**
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $amount, array $weights): array
    {
        if ($amount < 0 || collect($weights)->contains(fn (int $weight): bool => $weight < 0)) {
            throw new InvalidArgumentException('Allocation values cannot be negative.');
        }
        $totalWeight = array_sum($weights);
        if ($amount === 0) {
            return array_fill(0, count($weights), 0);
        }
        if ($totalWeight < 1) {
            throw new InvalidArgumentException('Allocation requires an eligible amount.');
        }

        $allocated = [];
        $remainders = [];
        foreach ($weights as $position => $weight) {
            [$share, $remainder] = self::multiplyDivideWithRemainder($amount, $weight, $totalWeight);
            $allocated[$position] = $share;
            $remainders[] = ['position' => $position, 'remainder' => $remainder];
        }

        $remaining = $amount - array_sum($allocated);
        usort($remainders, static fn (array $left, array $right): int => $right['remainder'] <=> $left['remainder'] ?: $left['position'] <=> $right['position']);
        for ($index = 0; $index < $remaining; $index++) {
            $allocated[$remainders[$index]['position']]++;
        }
        ksort($allocated);

        return array_values($allocated);
    }

    public static function roundToIncrement(int $amount, int $increment): int
    {
        if ($amount < 0 || $increment < 1) {
            throw new InvalidArgumentException('Rounding values are outside the supported range.');
        }
        $remainder = $amount % $increment;
        if ($remainder === 0) {
            return $amount;
        }

        return $remainder * 2 >= $increment
            ? $amount + ($increment - $remainder)
            : $amount - $remainder;
    }
}
