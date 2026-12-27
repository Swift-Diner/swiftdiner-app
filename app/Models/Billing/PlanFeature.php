<?php

namespace App\Models\Billing;

class PlanFeature extends PlanVersionPart
{
    public $timestamps = false;

    protected $casts = ['enabled' => 'boolean'];
}
