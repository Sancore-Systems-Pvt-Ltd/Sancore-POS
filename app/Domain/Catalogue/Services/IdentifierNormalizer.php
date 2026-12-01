<?php

namespace App\Domain\Catalogue\Services;

final class IdentifierNormalizer
{
    public function __invoke(string $value): string
    {
        return mb_strtoupper(trim($value), 'UTF-8');
    }
}
