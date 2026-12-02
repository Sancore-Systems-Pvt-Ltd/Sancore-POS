<?php

namespace App\Domain\Inventory\Enums;

enum StockCondition: string
{
    case Sellable = 'sellable';
    case Quarantined = 'quarantined';
    case Damaged = 'damaged';
}
