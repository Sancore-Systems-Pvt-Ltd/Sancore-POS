<?php

namespace App\Shared\Support;

use Illuminate\Support\Facades\DB;

/**
 * Presentation and form-input helpers for integer minor currency units.
 *
 * Amounts are always stored and calculated as integer minor units; this class only converts
 * between those integers and the two-decimal strings shown to (or typed by) operators.
 */
final class Money
{
    private static ?string $currency = null;

    public static function currency(): string
    {
        return self::$currency ??= (string) (DB::table('business_settings')->where('id', 1)->value('currency') ?: 'LKR');
    }

    public static function format(int|string|null $minor, ?string $currency = null, bool $withCurrency = true): string
    {
        if ($minor === null || $minor === '') {
            return '—';
        }
        $minor = (int) $minor;
        $sign = $minor < 0 ? '-' : '';
        $absolute = abs($minor);
        $text = $sign.number_format(intdiv($absolute, 100)).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);

        return $withCurrency ? ($currency ?? self::currency()).' '.$text : $text;
    }

    /** Plain decimal string suitable for an input value attribute. */
    public static function input(int|string|null $minor): string
    {
        if ($minor === null || $minor === '') {
            return '';
        }

        return str_replace(',', '', self::format($minor, null, false));
    }

    /**
     * Parse an operator-entered major-unit amount ("1,500.50") into minor units.
     * Returns null when the text is not a valid non-negative amount with at most two decimals.
     */
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        $text = str_replace([',', ' '], '', trim((string) $value));
        if (! preg_match('/\A(\d{1,13})(?:\.(\d{1,2}))?\z/', $text, $matches)) {
            return null;
        }

        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '0', 2, '0');
    }

    public static function quantity(int|string|null $quantity): string
    {
        if ($quantity === null || $quantity === '') {
            return '—';
        }
        $text = (string) $quantity;
        if (! str_contains($text, '.')) {
            return $text;
        }

        return rtrim(rtrim($text, '0'), '.') ?: '0';
    }
}
