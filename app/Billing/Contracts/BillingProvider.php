<?php

namespace App\Billing\Contracts;

use App\Billing\Provider\CheckoutRequest;
use App\Billing\Provider\ProviderPlan;
use App\Billing\Provider\ProviderRefund;
use App\Billing\Provider\ProviderSubscription;
use App\Billing\Provider\ProviderTransaction;
use Carbon\CarbonInterface;

/** The recurring-payment operations SwiftDinner needs. Every method may throw a ProviderException. */
interface BillingProvider
{
    public function isConfigured(): bool;

    /** Starts a hosted checkout and returns the page to send the owner to. */
    public function startCheckout(CheckoutRequest $request): string;

    /** Returns null when the provider does not know the reference. */
    public function transaction(string $reference): ?ProviderTransaction;

    public function subscription(string $code): ProviderSubscription;

    /** @return list<ProviderSubscription> */
    public function subscriptionsFor(int $customerId): array;

    public function createSubscription(string $customerCode, string $planCode, string $authorizationCode, CarbonInterface $startsAt): ProviderSubscription;

    public function stopSubscription(string $code, string $token): void;

    public function resumeSubscription(string $code, string $token): void;

    public function managementLink(string $code): string;

    public function plan(string $code): ProviderPlan;

    public function createPlan(string $name, string $interval, int $amount, string $currency): ProviderPlan;

    public function refund(string $reference, int $amount, string $currency, string $note): ProviderRefund;

    /** @return list<ProviderRefund> */
    public function refundsFor(int $transactionId): array;
}
