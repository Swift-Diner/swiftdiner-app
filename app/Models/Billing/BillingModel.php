<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Model;

/**
 * Billing records are written only by billing services, never from request input.
 */
abstract class BillingModel extends Model
{
    protected $guarded = ['id'];
}
