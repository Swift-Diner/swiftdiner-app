<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingRefund extends BillingModel
{
    public const REQUESTED = 'requested';

    public const FAILED = 'failed';

    public const PROCESSED = 'processed';

    protected $casts = ['amount' => 'integer'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(BillingInvoice::class, 'billing_invoice_id');
    }
}
