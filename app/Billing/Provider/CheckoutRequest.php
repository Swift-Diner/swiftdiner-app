<?php

namespace App\Billing\Provider;

final readonly class CheckoutRequest
{
    public function __construct(
        public string $reference,
        public string $email,
        public int $amount,
        public string $currency,
        public string $callbackUrl,
        /** Set only when the provider should start a recurring subscription after this payment. */
        public ?string $planCode = null,
    ) {}
}
