<?php

namespace App\Models;

use App\Tenancy\BelongsToRestaurant;
use App\Tenancy\RestaurantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use BelongsToRestaurant;

    use HasFactory;
    protected $table = "branches";
    protected $fillable = ['name', 'email', 'phone', 'latitude', 'longitude', 'city', 'state', 'zip_code', 'address', 'status', 'opening_hours'];
    protected static function booted(): void
    {
        static::addGlobalScope('assigned-branches', function (Builder $query) {
            $context = app(RestaurantContext::class);
            if ($context->membership && !$context->membership->isOwner()) {
                $query->whereIn('branches.id', DB::table('restaurant_membership_branches')
                    ->where('restaurant_membership_id', $context->membership->id)->select('branch_id'));
            } elseif ($context->tableId) {
                $query->where('branches.id', $context->branchId);
            }
        });
    }
    protected $casts = [
        'id'        => 'integer',
        'name'      => 'string',
        'email'     => 'string',
        'phone'     => 'string',
        'latitude'  => 'string',
        'longitude' => 'string',
        'city'      => 'string',
        'state'     => 'string',
        'zip_code'  => 'string',
        'address'   => 'string',
        'status'    => 'integer',
    ];
}
