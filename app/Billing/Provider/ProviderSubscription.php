<?php

namespace App\Billing\Provider;

use Carbon\CarbonInterface;

final readonly class ProviderSubscription
{
    public function __construct(
        public string $code,
        public string $token,
        public string $status,
        public ?string $planCode,
        public ?string $customerCode,
        public ?CarbonInterface $nextPaymentAt,
        public ?string $authorizationCode,
        public ?CarbonInterface $createdAt = null,
        /** Null when the provider did not include its latest charge attempt. */
        public ?bool $lastInvoicePaid = null,
    ) {}

    /** The provider will try to charge again. */
    public function willCharge(): bool
    {
        return in_array($this->status, ['active', 'attention'], true);
    }

    public function lastChargeFailed(): bool
    {
        return $this->status === 'attention';
    }
}
