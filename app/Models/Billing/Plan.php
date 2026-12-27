<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends BillingModel
{
    protected $casts = ['rank' => 'integer', 'retired_at' => 'datetime'];

    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** The version new trials, assignments, and purchases use. */
    public function currentVersion(): ?PlanVersion
    {
        return $this->versions()->where('status', PlanVersion::PUBLISHED)->orderByDesc('version')->first();
    }
}
