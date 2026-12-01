<?php

namespace App\Domain\Catalogue\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = ['parent_id', 'name', 'normalized_name', 'root_name_key', 'description', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
