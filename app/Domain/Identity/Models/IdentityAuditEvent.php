<?php

namespace App\Domain\Identity\Models;

use Illuminate\Database\Eloquent\Model;

class IdentityAuditEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['actor_id', 'subject_user_id', 'action', 'details', 'created_at'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }
}
