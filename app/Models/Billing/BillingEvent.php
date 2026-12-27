<?php

namespace App\Models\Billing;

use App\Billing\Enums\EventStatus;

class BillingEvent extends BillingModel
{
    protected $casts = [
        'payload' => 'encrypted:array',
        'status' => EventStatus::class,
        'attempts' => 'integer',
        'processing_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    protected $hidden = ['payload'];
}
