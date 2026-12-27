<?php

namespace Tests\Feature\Billing;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Keeps Paystack's side of the state and answers the HTTP calls the billing client makes. */
class FakePaystack
{
    public array $plans = [];

    public array $transactions = [];

    public array $subscriptions = [];

    public array $refunds = [];

    /** @var list<array{string, string, array}> */
    public array $calls = [];

    /** Paths that answer with a server error, such as "POST /subscription". */
    public array $broken = [];

    private array $customers = [];

    private int $sequence = 1000;

    public function __construct()
    {
        config(['billing.paystack.secret_key' => 'sk_test_billing', 'billing.paystack.webhook_secret' => 'whsec_test']);
        Http::preventStrayRequests();
        Http::fake(['api.paystack.co/*' => fn (Request $request) => $this->answer($request)]);
    }

    public function plan(string $code, string $interval, int $amount, string $currency = 'NGN'): void
    {
        $this->plans[$code] = ['id' => $this->sequence++, 'plan_code' => $code, 'interval' => $interval, 'amount' => $amount, 'currency' => $currency];
    }

    /** The diner's bank approves the hosted payment. A plan checkout also creates the subscription. */
    public function pay(string $reference, array $changes = []): void
    {
        $transaction = &$this->transactions[$reference];
        $transaction = array_merge($transaction, [
            'status' => 'success', 'paid_at' => now()->toIso8601ZuluString(),
            'authorization' => ['authorization_code' => 'AUTH_'.$transaction['id'], 'reusable' => true],
        ], $changes);
        if ($plan = $transaction['plan']) {
            $this->subscribe($transaction['customer'], $plan, $transaction['authorization']['authorization_code'], $this->after($plan, now()));
        }
    }

    /** Charges a subscription on its due date and returns the payment reference. */
    public function renew(string $code): string
    {
        $subscription = &$this->subscriptions[$code];
        $reference = 'renewal-'.$this->sequence;
        $plan = $subscription['plan']['plan_code'];
        $this->transactions[$reference] = [
            'id' => $this->sequence++, 'reference' => $reference, 'status' => 'success', 'amount' => $this->plans[$plan]['amount'],
            'currency' => $this->plans[$plan]['currency'], 'paid_at' => now()->toIso8601ZuluString(), 'customer' => $subscription['customer'],
            'plan' => $plan, 'authorization' => $subscription['authorization'] + ['reusable' => true],
        ];
        $subscription['status'] = 'active';
        $subscription['next_payment_date'] = $this->after($plan, now())->toIso8601ZuluString();
        $subscription['most_recent_invoice'] = ['status' => 'success', 'paid' => true];

        return $reference;
    }

    public function failRenewal(string $code): void
    {
        $this->subscriptions[$code]['status'] = 'attention';
        $this->subscriptions[$code]['next_payment_date'] = $this->after($this->subscriptions[$code]['plan']['plan_code'], now())->toIso8601ZuluString();
        $this->subscriptions[$code]['most_recent_invoice'] = ['status' => 'failed', 'paid' => 0];
    }

    /** @return list<string> */
    public function charging(): array
    {
        return array_keys(array_filter($this->subscriptions, fn ($item) => in_array($item['status'], ['active', 'attention'], true)));
    }

    public function count(string $method, string $path): int
    {
        return count(array_filter($this->calls, fn ($call) => $call[0] === $method && $call[1] === $path));
    }

    public function event(string $type, array $data): string
    {
        return json_encode(['event' => $type, 'data' => $data]);
    }

    /** @return array<string, string> */
    public function sign(string $body, ?int $at = null, string $secret = 'whsec_test'): array
    {
        $at ??= now()->getTimestamp();

        return ['Paystack-Signature' => "t={$at},v1=whk_old:".str_repeat('0', 128).',v1=whk_new:'.hash_hmac('sha512', $at.'.'.$body, $secret)];
    }

    private function answer(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $data = $request->method() === 'GET' ? [] : $request->data();
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->calls[] = [$request->method(), $path, $data];
        if (!$request->hasHeader('Authorization', 'Bearer sk_test_billing')) {
            return Http::response(['status' => false, 'code' => 'invalid_key'], 401);
        }
        if (in_array($request->method().' '.$path, $this->broken, true)) {
            return Http::response(['status' => false], 502);
        }
        $result = $this->route($request->method(), $path, $data, $query);

        return $result === null ? Http::response(['status' => false, 'code' => 'transaction_not_found'], 404)
            : Http::response(['status' => true, 'data' => $result]);
    }

    private function route(string $method, string $path, array $data, array $query): ?array
    {
        $parts = explode('/', trim($path, '/'));

        return match (true) {
            $path === '/transaction/initialize' => $this->initialize($data),
            str_starts_with($path, '/transaction/verify/') => $this->transactions[rawurldecode($parts[2])] ?? null,
            $path === '/subscription' && $method === 'GET' => array_values(array_filter($this->subscriptions, fn ($item) => $item['customer']['id'] === (int) $query['customer'])),
            $path === '/subscription' => $this->create($data),
            in_array($path, ['/subscription/disable', '/subscription/enable'], true) => $this->toggle($data, $parts[1] === 'enable'),
            ($parts[2] ?? '') === 'manage' => ['link' => 'https://paystack.com/manage/subscriptions/'.$parts[1]],
            $parts[0] === 'subscription' => $this->subscriptions[$parts[1]] ?? null,
            $path === '/plan' => $this->createPlan($data),
            $parts[0] === 'plan' => $this->plans[$parts[1]] ?? null,
            $path === '/refund' && $method === 'POST' => $this->refund($data),
            $path === '/refund' => array_values(array_filter($this->refunds, fn ($item) => $item['transaction'] === (int) $query['transaction'])),
        };
    }

    private function createPlan(array $data): array
    {
        $code = 'PLN_made_'.$this->sequence;
        $this->plan($code, $data['interval'], $data['amount'], $data['currency']);

        return $this->plans[$code];
    }

    private function initialize(array $data): array
    {
        $plan = $data['plan'] ?? null;
        $this->transactions[$data['reference']] = [
            'id' => $this->sequence++, 'reference' => $data['reference'], 'status' => 'abandoned', 'paid_at' => null,
            // A plan's own amount replaces the amount in the request.
            'amount' => $plan ? $this->plans[$plan]['amount'] : (int) $data['amount'], 'currency' => $data['currency'],
            'customer' => $this->customers[$data['email']] ??= ['id' => $this->sequence, 'customer_code' => 'CUS_'.$this->sequence++, 'email' => $data['email']],
            'plan' => $plan, 'authorization' => [],
        ];

        return ['authorization_url' => 'https://checkout.paystack.com/'.Str::random(8), 'access_code' => 'x', 'reference' => $data['reference']];
    }

    private function create(array $data): array
    {
        $customer = collect($this->customers)->firstWhere('customer_code', $data['customer']);
        $created = $this->subscribe($customer, $data['plan'], $data['authorization'], now()->parse($data['start_date']));

        return ['customer' => $customer['id'], 'plan' => $this->plans[$data['plan']]['id']] + $created;
    }

    private function toggle(array $data, bool $on): array
    {
        if ($this->subscriptions[$data['code']]['email_token'] !== $data['token']) {
            throw new \RuntimeException('Wrong token.');
        }
        $this->subscriptions[$data['code']]['status'] = $on ? 'active' : 'non-renewing';

        return [];
    }

    private function refund(array $data): array
    {
        $transaction = $this->transactions[$data['transaction']];

        return $this->refunds[] = ['id' => $this->sequence++, 'transaction' => $transaction['id'], 'status' => 'pending', 'amount' => $data['amount'], 'currency' => $transaction['currency']];
    }

    private function subscribe(array $customer, string $plan, string $authorization, $next): array
    {
        $code = 'SUB_'.$this->sequence++;

        return $this->subscriptions[$code] = [
            'subscription_code' => $code, 'email_token' => 'token-'.$code, 'status' => 'active', 'customer' => $customer, 'plan' => $this->plans[$plan],
            'authorization' => ['authorization_code' => $authorization], 'next_payment_date' => $next->toIso8601ZuluString(), 'createdAt' => now()->toIso8601ZuluString(),
        ];
    }

    private function after(string $plan, $date)
    {
        return $this->plans[$plan]['interval'] === 'annually' ? $date->copy()->addYearNoOverflow() : $date->copy()->addMonthNoOverflow();
    }
}
