<?php

namespace App\Models\Billing;

use App\Billing\Enums\CheckoutPurpose;
use App\Billing\Enums\CheckoutStatus;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingCheckout extends BillingModel
{
    protected $casts = [
        'purpose' => CheckoutPurpose::class,
        'status' => CheckoutStatus::class,
        'amount' => 'integer',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'authorization_url' => 'encrypted',
    ];

    protected $hidden = ['authorization_url'];

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    public function baseSubscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'base_subscription_id');
    }
}
