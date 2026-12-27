<?php

namespace App\Billing\Enums;

use Carbon\CarbonInterface;

enum Interval: string
{
    case Monthly = 'monthly';
    case Annually = 'annually';

    public function after(CarbonInterface $date): CarbonInterface
    {
        return match ($this) {
            self::Monthly => $date->copy()->addMonthNoOverflow(),
            self::Annually => $date->copy()->addYearNoOverflow(),
        };
    }

    /** Amount normalised to one month, for recurring revenue. */
    public function monthlyAmount(int $amount): float
    {
        return $this === self::Annually ? $amount / 12 : $amount;
    }
}
