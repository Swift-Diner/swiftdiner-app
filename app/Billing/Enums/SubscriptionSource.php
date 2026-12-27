<?php

namespace App\Billing\Enums;

enum SubscriptionSource: string
{
    case Trial = 'trial';
    case Paystack = 'paystack';
    /** Transitional or complimentary access assigned by platform staff. It ends on a fixed date. */
    case Platform = 'platform';
}
