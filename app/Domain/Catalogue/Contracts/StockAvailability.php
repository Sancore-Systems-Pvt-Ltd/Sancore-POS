<?php

namespace App\Domain\Catalogue\Contracts;

interface StockAvailability
{
    /** @param list<int> $variantIds @return array<int, string> */
    public function forVariants(array $variantIds): array;

    public function hasPostings(int $variantId): bool;
}
