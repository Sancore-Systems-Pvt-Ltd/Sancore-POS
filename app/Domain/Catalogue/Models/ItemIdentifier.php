<?php

namespace App\Domain\Catalogue\Models;

use Illuminate\Database\Eloquent\Model;

class ItemIdentifier extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
