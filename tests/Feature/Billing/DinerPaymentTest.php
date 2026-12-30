<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\Enforcement;
use App\Enums\Activity;
use App\Http\Controllers\Frontend\PaymentController;
use App\Http\Requests\PaymentRequest;
use App\Models\GatewayOption;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Platform\PlatformStaff;
use App\Models\Restaurant;
use App\Models\User;
use App\Platform\PlatformActor;
use App\Platform\RestaurantAdministration;
use App\Platform\PlatformRole;
use App\Services\PaymentManagerService;
use Illuminate\Testing\TestResponse;

class DinerPaymentTest extends BillingTestCase
{
    private Restaurant $restaurant;

    private User $owner;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->restaurant = $this->restaurant($this->owner, 'kitchen');
        $this->gateway = $this->within($this->restaurant, function () {
            PaymentGateway::create(['name' => 'Cash', 'slug' => 'cashondelivery', 'misc' => '', 'status' => Activity::ENABLE]);
            $gateway = PaymentGateway::create(['name' => 'Paystack', 'slug' => 'paystack', 'misc' => '', 'status' => Activity::DISABLE]);
            foreach (['public_key', 'secret_key', 'payment_url', 'mode', 'status'] as $option) {
                GatewayOption::create(['model_id' => $gateway->id, 'model_type' => PaymentGateway::class, 'option' => 'paystack_'.$option, 'value' => '', 'type' => 5, 'activities' => '']);
            }

            return $gateway;
        });
        $this->actAs($this->owner);
    }

    public function test_a_gateway_needs_the_plan_and_an_approval(): void
    {
        $this->putJson('/api/admin/setting/payment-gateway', [], ['X-Restaurant-Id' => $this->restaurant->id])->assertNotFound();
        $this->onPlan($this->restaurant, 'starter');
        $this->enable()->assertForbidden()->assertJson(['code' => 'feature_unavailable', 'key' => 'online_diner_payments']);
        $this->approve();
        $this->enable()->assertForbidden();
        $this->approve(false);
        $this->onPlan($this->restaurant, 'growth');
        $this->enable()->assertForbidden();
        $this->enable(Activity::DISABLE)->assertSuccessful();
        $this->assertSame(Activity::DISABLE, PaymentGateway::withoutGlobalScopes()->find($this->gateway->id)->status);
        $this->approve();
        $this->enable()->assertSuccessful();
        $this->assertSame(Activity::ENABLE, PaymentGateway::withoutGlobalScopes()->find($this->gateway->id)->status);
    }

    public function test_a_guest_cannot_start_an_online_payment_without_access_and_learns_nothing_about_the_plan(): void
    {
        $this->gateway->forceFill(['status' => Activity::ENABLE])->save();
        $this->onPlan($this->restaurant, 'growth');
        $this->qrOrder($this->restaurant, $this->table($this->restaurant), $this->item($this->restaurant), 'online-payment-0001')->assertCreated();
        $order = Order::withoutGlobalScopes()->sole();
        $manager = new class extends PaymentManagerService
        {
            public function gateway(...$args): static
            {
                return $this;
            }

            public function status()
            {
                return true;
            }

            public function payment($order, $request)
            {
                return redirect('https://pay.example.test');
            }

            public function success($order, $request)
            {
                return response('settled');
            }
        };
        $this->app->instance(PaymentManagerService::class, $manager);
        // The public payment page has no restaurant context yet, so restaurant orders are not found there.
        $this->post("/payment/{$order->id}/pay", ['paymentMethod' => 'paystack'])->assertNotFound();

        $request = PaymentRequest::create('/', 'POST', ['paymentMethod' => 'paystack']);
        $pay = fn () => $this->within($this->restaurant, fn () => app(PaymentController::class)->payment($order, $request));
        $refused = $pay();
        $this->assertStringEndsWith("/payment/{$order->id}/pay", $refused->getTargetUrl());
        $this->assertSame('The payment gateway is disable', $refused->getSession()->get('error'));
        // A payment that had already started still settles.
        $this->assertSame('settled', app(PaymentController::class)->success($this->gateway, $order, $request)->getContent());
        $this->approve();
        $this->assertSame('https://pay.example.test', $pay()->getTargetUrl());
    }

    public function test_report_only_restaurants_keep_their_gateways(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        app(RestaurantAdministration::class)->setEnforcement($this->restaurant, Enforcement::Report, 'Rollout');
        $this->enable()->assertSuccessful();
    }

    private function enable(int $status = Activity::ENABLE): TestResponse
    {
        $operator = $this->user(\Illuminate\Support\Str::uuid().'@example.test');
        PlatformStaff::create(['user_id' => $operator->id, 'role' => PlatformRole::Administrator]);
        $this->app['auth']->forgetGuards();

        return $this->withToken($operator->createToken('settings')->plainTextToken)
            ->putJson("/api/platform/restaurants/{$this->restaurant->id}/settings/payment-gateway", [
            'payment_type' => 'paystack', 'paystack_public_key' => 'pk', 'paystack_secret_key' => 'sk', 'paystack_payment_url' => 'https://api.example.test',
            'paystack_mode' => '5', 'paystack_status' => $status,
        ], ['X-Restaurant-Id' => $this->restaurant->id]);
    }

    private function approve(bool $approved = true): void
    {
        app(PlatformActor::class)->label = 'test';
        app(RestaurantAdministration::class)->approveOnlinePayments($this->restaurant, $approved, 'Settlement test passed');
    }
}
