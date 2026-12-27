<?php

namespace App\Models\Billing;

use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends BillingModel
{
    protected $casts = [
        'source' => SubscriptionSource::class,
        'status' => SubscriptionStatus::class,
        'trial_ends_at' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'grace_ends_at' => 'datetime',
        'ended_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'provider_setup_required' => 'boolean',
        'provider_token' => 'encrypted',
    ];

    protected $hidden = ['provider_token', 'provider_subscription_code'];

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(SubscriptionChange::class);
    }

    public function openChange(): ?SubscriptionChange
    {
        return $this->changes()->whereIn('status', ChangeStatus::open())->latest('id')->first();
    }

    public function isPaid(): bool
    {
        return $this->source === SubscriptionSource::Paystack;
    }
}
