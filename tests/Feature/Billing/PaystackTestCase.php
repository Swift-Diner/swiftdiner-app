<?php

namespace Tests\Feature\Billing;

use App\Billing\Catalogue\PlanCatalogue;
use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\AccessState;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

abstract class PaystackTestCase extends BillingTestCase
{
    protected FakePaystack $paystack;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->paystack = new FakePaystack;
        foreach (['starter' => 100000, 'growth' => 300000, 'pro' => 900000] as $plan => $amount) {
            $this->publish($plan, $amount);
        }
    }

    protected function publish(string $planCode, int $monthly): PlanVersion
    {
        $catalogue = app(PlanCatalogue::class);
        $draft = $catalogue->draft(Plan::where('code', $planCode)->firstOrFail());
        $prices = [];
        foreach (['monthly' => $monthly, 'annually' => $monthly * 10] as $interval => $amount) {
            $code = "PLN_{$planCode}_{$draft->version}_{$interval}";
            $this->paystack->plan($code, $interval, $amount);
            $prices[] = ['interval' => $interval, 'currency' => 'NGN', 'amount' => $amount, 'provider_plan_code' => $code];
        }

        return $catalogue->publish($catalogue->update($draft, $draft->featureMap(), $draft->limitMap(), $prices));
    }

    protected function price(string $plan, string $interval = 'monthly'): PlanPrice
    {
        return Plan::where('code', $plan)->firstOrFail()->currentVersion()->prices()->where('interval', $interval)->firstOrFail();
    }

    protected function billing(Restaurant $restaurant, string $path = ''): string
    {
        return "/api/restaurants/{$restaurant->id}/billing{$path}";
    }

    protected function quote(Restaurant $restaurant, PlanPrice $price): array
    {
        return $this->postJson($this->billing($restaurant, '/quote'), ['price_id' => $price->id])->assertOk()->json('quote');
    }

    protected function startCheckout(Restaurant $restaurant, PlanPrice $price): string
    {
        return $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $price->id, 'amount' => $this->quote($restaurant, $price)['amount_due']])
            ->assertCreated()->json('reference');
    }

    /** Buys a plan through checkout, payment, and the return page. */
    protected function buy(Restaurant $restaurant, PlanPrice $price): string
    {
        $reference = $this->startCheckout($restaurant, $price);
        $this->paystack->pay($reference);
        $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertOk()->assertJsonPath('status', 'completed');

        return $reference;
    }

    protected function deliver(string $type, array $data): TestResponse
    {
        $body = $this->paystack->event($type, $data);

        return $this->call('POST', '/api/billing/webhooks/paystack', server: $this->transformHeadersToServerVars($this->paystack->sign($body) + ['Content-Type' => 'application/json']), content: $body);
    }

    protected function charged(string $reference): TestResponse
    {
        return $this->deliver('charge.success', ['reference' => $reference, 'customer' => $this->paystack->transactions[$reference]['customer']]);
    }

    protected function state(Restaurant $restaurant): AccessState
    {
        return app(EntitlementService::class)->for($restaurant->id)->state;
    }

    protected function planCode(Restaurant $restaurant): ?string
    {
        return app(EntitlementService::class)->for($restaurant->id)->plan?->plan->code;
    }

    protected function subscriptionCode(Restaurant $restaurant): ?string
    {
        return $this->account($restaurant)->currentSubscription->provider_subscription_code;
    }

    protected function ownerOf(string $slug): array
    {
        $owner = $this->user($slug.'@example.test');
        $this->actAs($owner);

        return [$owner, $this->restaurant($owner, $slug)];
    }
}
