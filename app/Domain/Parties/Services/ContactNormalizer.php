<?php

namespace App\Domain\Parties\Services;

final class ContactNormalizer
{
    public function name(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    public function contact(string $type, string $value): string
    {
        $value = trim($value);

        return match ($type) {
            'email' => mb_strtolower($value),
            'phone' => (string) preg_replace('/[^0-9+]/', '', $value),
            default => mb_strtolower((string) preg_replace('/\s+/u', ' ', $value)),
        };
    }
}
