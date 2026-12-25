<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantInvitation extends Model
{
    protected $fillable = ['restaurant_id', 'email', 'role_id', 'branch_ids', 'expires_at', 'accepted_at'];

    protected function casts(): array
    {
        return ['branch_ids' => 'array', 'expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }
}
