<?php

namespace App\Models\Platform;

use App\Models\User;
use App\Platform\PlatformPermission;
use App\Platform\PlatformRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformStaff extends Model
{
    protected $table = 'platform_staff';

    protected $guarded = ['id'];

    protected $hidden = ['totp_secret', 'recovery_codes', 'totp_last_step'];

    protected $casts = [
        'role' => PlatformRole::class,
        'extra_permissions' => 'array',
        'totp_secret' => 'encrypted',
        'recovery_codes' => 'encrypted:array',
        'totp_confirmed_at' => 'datetime',
        'totp_last_step' => 'integer',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    /** A set-up that was started but never confirmed does not count. */
    public function usesAuthenticator(): bool
    {
        return $this->totp_confirmed_at !== null;
    }

    public function allows(PlatformPermission $permission): bool
    {
        return in_array($permission->value, $this->permissionNames(), true);
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        $extra = array_intersect($this->extra_permissions ?? [], array_column(PlatformRole::grantable(), 'value'));

        return array_values(array_unique([...array_column($this->role->permissions(), 'value'), ...$extra]));
    }
}
