<?php

namespace App\Models\Billing;

class RestaurantSuspension extends BillingModel
{
    public $timestamps = false;

    protected $casts = ['suspended_at' => 'datetime', 'lifted_at' => 'datetime'];
}
