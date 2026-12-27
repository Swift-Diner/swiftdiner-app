<?php

namespace App\Models\Billing;

use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionChange extends BillingModel
{
    protected $casts = [
        'type' => ChangeType::class,
        'status' => ChangeStatus::class,
        'effective_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'applied_at' => 'datetime',
        'provider_token' => 'encrypted',
    ];

    protected $hidden = ['provider_token', 'provider_subscription_code'];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function toVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'to_plan_version_id');
    }

    public function toPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'to_plan_price_id');
    }
}
