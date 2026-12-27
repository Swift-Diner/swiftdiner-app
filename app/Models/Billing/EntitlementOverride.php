<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Builder;

class EntitlementOverride extends BillingModel
{
    public const FEATURE = 'feature';

    public const LIMIT = 'limit';

    protected $casts = ['value' => 'integer', 'starts_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function scopeInEffect(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('starts_at', '<=', now())->where('expires_at', '>', now());
    }
}
