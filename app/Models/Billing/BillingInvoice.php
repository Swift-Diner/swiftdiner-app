<?php

namespace App\Models\Billing;

use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingInvoice extends BillingModel
{
    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    protected $casts = ['amount' => 'integer', 'refunded_amount' => 'integer', 'paid_at' => 'datetime'];

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(BillingRefund::class);
    }
}
