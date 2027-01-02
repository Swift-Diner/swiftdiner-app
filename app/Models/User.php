<?php

namespace App\Models;


use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\Role as Roles;
use App\Enums\Status;
use App\Models\Address;
use App\Tenancy\RestaurantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;
use App\Traits\MultiTenantModelTrait;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Notifications\Notifiable;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\SoftDeletes;


class User extends Authenticatable implements HasMedia
{
    use InteractsWithMedia;
    use HasApiTokens;
    use HasFactory;
    use HasRoles {
        scopeRole as private scopeGlobalRole;
    }
    use MultiTenantModelTrait;
    use Notifiable;
    use SoftDeletes;


    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */

    protected $table = "users";
    protected $dates = ['deleted_at'];
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'phone',
        'branch_id',
        'country_code',
        'is_guest',
        'status',
        'email_verified_at'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'id'                => 'integer',
        'name'              => 'string',
        'email'             => 'string',
        'password'          => 'string',
        'username'          => 'string',
        'phone'             => 'string',
        'branch_id'         => 'integer',
        'country_code'      => 'string',
        'is_guest'          => 'integer',
        'status'            => 'integer',
        'email_verified_at' => 'datetime',
        'platform_suspended_at' => 'datetime',
        'platform_prior_status' => 'integer',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
    ];


    protected $appends = ['myrole'];

    protected static function boot()
    {
        parent::boot();
        static::addGlobalScope('restaurant-users', function (Builder $query) {
            $context = app(RestaurantContext::class);
            if ($id = $context->id()) {
                $query->where(function (Builder $users) use ($id) {
                    $users->where('users.created_for_restaurant_id', $id)
                        ->orWhereHas('restaurantMemberships', fn ($members) => $members->where('restaurant_id', $id));
                });
                if ($context->membership && !$context->membership->isOwner() && $context->branchId) {
                    $branch = $context->branchId;
                    $query->where(function (Builder $users) use ($id, $branch) {
                        $users->where(fn (Builder $customers) => $customers->where('users.created_for_restaurant_id', $id)
                            ->whereIn('users.branch_id', [0, $branch]))
                            ->orWhereHas('restaurantMemberships', fn ($members) => $members->where('restaurant_id', $id)
                                ->where(fn ($membership) => $membership->where('role_id', Roles::CUSTOMER)
                                    ->orWhereHas('branches', fn ($assigned) => $assigned->whereKey($branch))))
                            ->orWhere('users.id', app(RestaurantContext::class)->membership->user_id);
                    });
                }
            } elseif ($context->legacyAdmin) {
                $query->whereNull('users.created_for_restaurant_id')->where('users.workspace_registered', false);
                if ($branch = Auth::user()?->branch_id) {
                    $query->whereIn('users.branch_id', [0, $branch]);
                }
            }
        });
        static::creating(function (User $user) {
            $context = app(RestaurantContext::class);
            $user->created_for_restaurant_id ??= $context->id();
            if ($context->membership && $context->branchId) {
                $user->branch_id = $context->branchId;
            }
        });

        static::updating(function ($user) {
            if ($user->isDirty('email')) {
                $user->restaurant_email_verified_at = null;
                $user->google_id = null;
            }

            if ($user->id === 1 && !$user->workspace_registered && !$user->created_for_restaurant_id) {
                $user->status = Status::ACTIVE;
            }
            // Only platform staff can lift a platform suspension, whatever a restaurant saves.
            if ($user->platform_suspended_at) {
                $user->status = Status::INACTIVE;
            }
        });
    }

    public function restaurantMemberships(): HasMany
    {
        return $this->hasMany(RestaurantMembership::class);
    }

    public function selectedRestaurantMembership(): HasOne
    {
        return $this->hasOne(RestaurantMembership::class)->where('restaurant_id', app(RestaurantContext::class)->id());
    }

    public function restaurants(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Restaurant::class, 'restaurant_memberships')->withPivot(['id', 'role_id'])->withTimestamps();
    }

    public function scopeRole(Builder $query, $roles, $guard = null, $without = false): Builder
    {
        $restaurantId = app(RestaurantContext::class)->id();
        if (!$restaurantId || !is_int($roles) || $without) {
            return $this->scopeGlobalRole($query, $roles, $guard, $without);
        }

        return $query->whereHas('restaurantMemberships', fn (Builder $members) => $members
            ->where('restaurant_id', $restaurantId)->where('role_id', $roles));
    }

    public function getMyRoleAttribute()
    {
        return $this->roles->pluck('id', 'id')->first();
    }

    public function getrole(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Role::class, 'id', 'myrole');
    }

    public function addresses(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function getFirstNameAttribute(): string
    {
        $name = explode(' ', $this->name, 2);
        return $name[0];
    }

    public function getLastNameAttribute(): string
    {
        $name = explode(' ', $this->name, 2);
        return !empty($name[1]) ? $name[1] : '';
    }

    public function getImageAttribute(): string
    {
        if (!empty($this->getFirstMediaUrl('profile'))) {
            return asset($this->getFirstMediaUrl('profile'));
        }
        return asset('images/default/profile.png');
    }

    public function orders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Order::class, 'user_id', 'id');
    }

    public function messages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MessageHistory::class, 'user_id', 'id')->where('is_read', Ask::NO);
    }
}
