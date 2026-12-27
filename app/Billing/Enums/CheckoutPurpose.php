<?php

namespace App\Billing\Enums;

enum CheckoutPurpose: string
{
    /** First payment. Paystack creates the recurring subscription from the plan code. */
    case Subscribe = 'subscribe';
    /** One-off payment for the price difference. The recurring subscription is moved afterwards. */
    case Upgrade = 'upgrade';
    /** One-off payment for a missed renewal. The recurring subscription is recreated afterwards. */
    case Recover = 'recover';

    public function usesProviderPlan(): bool
    {
        return $this === self::Subscribe;
    }
}
