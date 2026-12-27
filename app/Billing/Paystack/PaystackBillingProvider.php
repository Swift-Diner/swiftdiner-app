<?php

namespace App\Billing\Paystack;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Provider\CheckoutRequest;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderPlan;
use App\Billing\Provider\ProviderRefund;
use App\Billing\Provider\ProviderSubscription;
use App\Billing\Provider\ProviderTransaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class PaystackBillingProvider implements BillingProvider
{
    public function __construct(private PaystackClient $client) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function startCheckout(CheckoutRequest $request): string
    {
        $data = $this->client->post('/transaction/initialize', array_filter([
            'email' => $request->email,
            'amount' => (string) $request->amount,
            'currency' => $request->currency,
            'reference' => $request->reference,
            'callback_url' => $request->callbackUrl,
            'plan' => $request->planCode,
            'channels' => config('billing.paystack.channels'),
        ], fn ($value) => $value !== null));
        $url = (string) ($data['authorization_url'] ?? '');
        if (($data['reference'] ?? null) !== $request->reference || !str_starts_with($url, 'https://')) {
            throw new ProviderException('Paystack returned an unexpected checkout.', temporary: false);
        }

        return $url;
    }

    public function transaction(string $reference): ?ProviderTransaction
    {
        $data = $this->client->get('/transaction/verify/'.rawurlencode($reference));

        return $data ? new ProviderTransaction(
            id: (int) $data['id'],
            reference: (string) $data['reference'],
            status: (string) $data['status'],
            amount: (int) $data['amount'],
            currency: (string) $data['currency'],
            paidAt: $this->date($data['paid_at'] ?? null),
            customerId: isset($data['customer']['id']) ? (int) $data['customer']['id'] : null,
            customerCode: $data['customer']['customer_code'] ?? null,
            planCode: $this->planCode($data['plan_object'] ?? null) ?? $this->planCode($data['plan'] ?? null),
            authorizationCode: $data['authorization']['authorization_code'] ?? null,
            reusable: (bool) ($data['authorization']['reusable'] ?? false),
        ) : null;
    }

    public function subscription(string $code): ProviderSubscription
    {
        $data = $this->client->get('/subscription/'.rawurlencode($code));

        return $data ? $this->subscriptionFrom($data) : throw new ProviderException('Paystack has no such subscription.', temporary: false);
    }

    public function subscriptionsFor(int $customerId): array
    {
        $rows = $this->client->get('/subscription', ['customer' => $customerId, 'perPage' => 100]) ?? [];

        return array_values(array_map($this->subscriptionFrom(...), array_filter($rows, 'is_array')));
    }

    public function createSubscription(string $customerCode, string $planCode, string $authorizationCode, CarbonInterface $startsAt): ProviderSubscription
    {
        $data = $this->client->post('/subscription', [
            'customer' => $customerCode, 'plan' => $planCode, 'authorization' => $authorizationCode,
            'start_date' => $startsAt->copy()->utc()->toIso8601ZuluString(),
        ]);

        return $this->subscriptionFrom(['plan' => $planCode, 'customer' => ['customer_code' => $customerCode]] + $data);
    }

    public function stopSubscription(string $code, string $token): void
    {
        $this->client->post('/subscription/disable', ['code' => $code, 'token' => $token]);
    }

    public function resumeSubscription(string $code, string $token): void
    {
        $this->client->post('/subscription/enable', ['code' => $code, 'token' => $token]);
    }

    public function managementLink(string $code): string
    {
        $link = (string) ($this->client->get('/subscription/'.rawurlencode($code).'/manage/link')['link'] ?? '');
        if (!str_starts_with($link, 'https://')) {
            throw new ProviderException('Paystack did not return a management link.');
        }

        return $link;
    }

    public function plan(string $code): ProviderPlan
    {
        $data = $this->client->get('/plan/'.rawurlencode($code)) ?? throw new ProviderException('Paystack has no such plan.', temporary: false);

        return new ProviderPlan((string) $data['plan_code'], (string) $data['interval'], (int) $data['amount'], (string) $data['currency']);
    }

    public function createPlan(string $name, string $interval, int $amount, string $currency): ProviderPlan
    {
        $data = $this->client->post('/plan', ['name' => $name, 'interval' => $interval, 'amount' => $amount, 'currency' => $currency]);

        return new ProviderPlan((string) $data['plan_code'], (string) $data['interval'], (int) $data['amount'], (string) $data['currency']);
    }

    public function refund(string $reference, int $amount, string $currency, string $note): ProviderRefund
    {
        return $this->refundFrom($this->client->post('/refund', [
            'transaction' => $reference, 'amount' => $amount, 'currency' => $currency, 'merchant_note' => $note,
        ]));
    }

    public function refundsFor(int $transactionId): array
    {
        $rows = $this->client->get('/refund', ['transaction' => $transactionId, 'perPage' => 100]) ?? [];

        return array_values(array_map($this->refundFrom(...), array_filter($rows, 'is_array')));
    }

    private function subscriptionFrom(array $data): ProviderSubscription
    {
        $invoice = $data['most_recent_invoice'] ?? null;

        return new ProviderSubscription(
            code: (string) $data['subscription_code'],
            token: (string) ($data['email_token'] ?? ''),
            status: (string) $data['status'],
            planCode: $this->planCode($data['plan'] ?? null),
            customerCode: is_array($data['customer'] ?? null) ? ($data['customer']['customer_code'] ?? null) : null,
            nextPaymentAt: $this->date($data['next_payment_date'] ?? null),
            authorizationCode: is_array($data['authorization'] ?? null) ? ($data['authorization']['authorization_code'] ?? null) : null,
            createdAt: $this->date($data['createdAt'] ?? null),
            lastInvoicePaid: is_array($invoice) && isset($invoice['status'])
                ? in_array($invoice['status'], ['success', 'paid'], true) : null,
        );
    }

    private function refundFrom(array $data): ProviderRefund
    {
        return new ProviderRefund((string) $data['id'], (string) $data['status'], (int) $data['amount'], (string) $data['currency']);
    }

    private function planCode(mixed $plan): ?string
    {
        $code = is_array($plan) ? ($plan['plan_code'] ?? null) : $plan;

        return is_string($code) && $code !== '' ? $code : null;
    }

    /** Dates are stored in the application's timezone, so convert before anything saves them. */
    private function date(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone')) : null;
    }
}
