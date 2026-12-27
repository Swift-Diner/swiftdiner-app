<?php

namespace App\Models\Billing;

class PlanLimit extends PlanVersionPart
{
    public $timestamps = false;

    protected $casts = ['value' => 'integer'];
}
