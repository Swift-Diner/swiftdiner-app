<?php

namespace App\Models;

use App\Tenancy\BelongsToRestaurant;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Addon extends Model
{
    use BelongsToRestaurant;

    use HasFactory;
}
