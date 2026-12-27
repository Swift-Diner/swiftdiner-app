<?php

namespace App\Billing\Provider;

use Carbon\CarbonInterface;

final readonly class ProviderTransaction
{
    public function __construct(
        public int $id,
        public string $reference,
        public string $status,
        public int $amount,
        public string $currency,
        public ?CarbonInterface $paidAt,
        public ?int $customerId,
        public ?string $customerCode,
        public ?string $planCode,
        public ?string $authorizationCode,
        public bool $reusable,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'success';
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['success', 'failed', 'reversed'], true);
    }
}
