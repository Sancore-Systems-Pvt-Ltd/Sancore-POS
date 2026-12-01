<?php

namespace App\Domain\Catalogue\Services;

final class CombinationKey
{
    public function __invoke(array $attributes): string
    {
        if ($attributes === []) {
            return hash('sha256', 'default');
        }

        $normalized = [];
        foreach ($attributes as $name => $value) {
            $normalized[mb_strtolower(trim((string) $name), 'UTF-8')]
                = mb_strtolower(trim((string) $value), 'UTF-8');
        }
        ksort($normalized, SORT_STRING);

        return hash('sha256', collect($normalized)
            ->map(fn (string $value, string $name): string => $name.'='.$value)
            ->implode('|'));
    }
}
