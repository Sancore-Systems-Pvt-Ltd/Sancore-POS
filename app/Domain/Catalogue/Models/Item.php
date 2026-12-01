<?php

namespace App\Domain\Catalogue\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'returnable' => 'boolean',
            'deactivated_at' => 'datetime',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ItemVariant::class);
    }
}
