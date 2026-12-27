<?php

namespace App\Billing\Enums;

enum CheckoutStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';
    case Superseded = 'superseded';
    /** Money was received but the payment does not match what was requested. A person has to decide. */
    case Review = 'review';

    public function isSettled(): bool
    {
        return in_array($this, [self::Completed, self::Review], true);
    }
}
