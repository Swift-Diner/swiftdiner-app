<?php

namespace App\Billing\Provider;

final readonly class ProviderRefund
{
    public function __construct(public string $id, public string $status, public int $amount, public string $currency) {}
}
