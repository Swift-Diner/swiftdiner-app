<?php

namespace App\Billing\Subscriptions;

use App\Billing\Enums\CheckoutPurpose;
use App\Models\Billing\PlanPrice;
use Carbon\CarbonInterface;

final readonly class Quote
{
    public function __construct(
        public PlanPrice $price,
        /** Null when the change waits for the next renewal and nothing is due now. */
        public ?CheckoutPurpose $purpose,
        public int $amountDue,
        public int $credit,
        public CarbonInterface $effectiveAt,
        public CarbonInterface $renewsAt,
    ) {}

    public function isImmediate(): bool
    {
        return $this->purpose !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mode' => $this->isImmediate() ? 'now' : 'renewal',
            'purpose' => $this->purpose?->value,
            'amount_due' => $this->amountDue,
            'credit' => $this->credit,
            'currency' => $this->price->currency,
            'effective_at' => $this->effectiveAt->toIso8601String(),
            'renews_at' => $this->renewsAt->toIso8601String(),
            'renewal_amount' => $this->price->amount,
        ];
    }
}
