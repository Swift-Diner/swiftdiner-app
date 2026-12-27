<?php

namespace App\Billing\Enums;

enum ChangeStatus: string
{
    /** Saved locally and waiting for the provider to confirm it. */
    case Pending = 'pending';
    /** Confirmed by the provider and waiting for its effective date. */
    case Scheduled = 'scheduled';
    case Applied = 'applied';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Pending, self::Scheduled];
    }
}
