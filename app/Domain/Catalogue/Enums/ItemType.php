<?php

namespace App\Domain\Catalogue\Enums;

enum ItemType: string
{
    case Goods = 'goods';
    case Service = 'service';
}
