<?php

namespace App\Models\Billing;

class TrialClaim extends BillingModel
{
    public $timestamps = false;

    protected $casts = ['claimed_at' => 'datetime'];
}
