<?php

namespace App\Models\Billing;

use App\Billing\Enums\Interval;

class PlanPrice extends PlanVersionPart
{
    protected $casts = ['amount' => 'integer', 'interval' => Interval::class, 'provider_verified_at' => 'datetime'];

    /** A price can be shown before its plan exists at Paystack, but only paid for afterwards. */
    public function isPayable(): bool
    {
        return $this->provider_plan_code !== null && $this->provider_verified_at !== null;
    }

    /** Adding the missing Paystack plan changes nothing that a customer agreed to. */
    protected function mayChangeWhenPublished(): bool
    {
        return $this->getOriginal('provider_plan_code') === null
            && array_diff(array_keys($this->getDirty()), ['provider_plan_code', 'provider_verified_at', 'updated_at']) === [];
    }

    /** @return array{id: int, interval: string, amount: int, currency: string} */
    public function summary(): array
    {
        return [
            'id' => $this->id, 'interval' => $this->interval->value,
            'amount' => $this->amount, 'currency' => $this->currency,
        ];
    }
}
