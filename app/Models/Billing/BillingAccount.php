<?php

namespace App\Models\Billing;

use App\Billing\Enums\Enforcement;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingAccount extends BillingModel
{
    protected $table = 'restaurant_billing_accounts';

    protected $casts = [
        'enforcement' => Enforcement::class,
        'contact_review_required_at' => 'datetime',
        'online_payments_approved_at' => 'datetime',
        'provider_synced_at' => 'datetime',
    ];

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function currentSubscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'current_subscription_id');
    }

    public function isEnforced(): bool
    {
        return $this->enforcement === Enforcement::Enforce;
    }
}
