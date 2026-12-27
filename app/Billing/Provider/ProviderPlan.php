<?php

namespace App\Billing\Provider;

final readonly class ProviderPlan
{
    public function __construct(public string $code, public string $interval, public int $amount, public string $currency) {}
}
