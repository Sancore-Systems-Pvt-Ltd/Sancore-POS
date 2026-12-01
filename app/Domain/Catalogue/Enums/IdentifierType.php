<?php

namespace App\Domain\Catalogue\Enums;

enum IdentifierType: string
{
    case Barcode = 'barcode';
    case Supplier = 'supplier';
    case Internal = 'internal';
}
