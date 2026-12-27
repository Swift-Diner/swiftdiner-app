<?php

namespace App\Models\Billing;

class UsagePeriod extends BillingModel
{
    protected $casts = ['used' => 'integer'];
}
