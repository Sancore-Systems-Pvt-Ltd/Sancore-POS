<?php

namespace App\Domain\Catalogue\Enums;

enum TrackingMode: string
{
    case Untracked = 'untracked';
    case Quantity = 'quantity';
    case Serialized = 'serialized';
}
