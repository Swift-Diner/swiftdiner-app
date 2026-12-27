<?php

namespace App\Billing\Enums;

/** What a restaurant can do right now, derived from recorded deadlines instead of scheduled jobs. */
enum AccessState: string
{
    /** The restaurant has not been brought into billing yet. */
    case Unmanaged = 'unmanaged';
    case None = 'none';
    case Trialing = 'trialing';
    case Active = 'active';
    case Grace = 'grace';
    case Expired = 'expired';

    public function isOpen(): bool
    {
        return !in_array($this, [self::None, self::Expired], true);
    }
}
