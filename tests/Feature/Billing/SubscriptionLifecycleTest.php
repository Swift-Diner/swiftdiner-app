<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\AccessState;
use App\Billing\Enums\EventStatus;
use App\Billing\Notices\LifecycleNotices;
use App\Billing\Reconciliation\BillingReconciler;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Subscription;
use Illuminate\Support\Facades\DB;

class SubscriptionLifecycleTest extends PaystackTestCase
{
    public function test_an_upgrade_charges_the_difference_and_moves_the_recurring_payment(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('starter'));
        $old = $this->subscriptionCode($restaurant);
        DB::table('usage_periods')->insert(['restaurant_id' => $restaurant->id, 'metric' => 'monthly_orders', 'period_start' => '2027-03-01', 'used' => 400]);

        $this->travelTo('2027-03-11 09:00:00');
        // 21 of 31 days are left: (900000 - 100000) * 21 / 31.
        $quote = $this->quote($restaurant, $this->price('pro'));
        $this->assertSame(['now', 'upgrade', 541936], [$quote['mode'], $quote['purpose'], $quote['amount_due']]);
        $this->assertStringStartsWith('2027-04-01', $quote['renews_at']);
        $this->assertContains('POS and printable receipts', $quote['features_gained']);
        $this->assertContains('Online diner payments', $quote['features_gained']);
        $this->buy($restaurant, $this->price('pro'));

        $this->assertSame('pro', $this->planCode($restaurant));
        $this->assertSame(400, $this->usage($restaurant));
        $this->assertSame('2027-04-01', $this->account($restaurant)->currentSubscription->current_period_end->toDateString());
        $this->assertSame('non-renewing', $this->paystack->subscriptions[$old]['status']);
        $new = $this->subscriptionCode($restaurant);
        $this->assertSame([$new], $this->paystack->charging());
        $this->assertStringStartsWith('2027-04-01', $this->paystack->subscriptions[$new]['next_payment_date']);
        $this->assertDatabaseHas('subscription_changes', ['type' => 'upgrade', 'status' => 'applied']);
    }

    public function test_an_upgrade_survives_a_provider_failure_without_a_second_charge(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('starter'));
        $old = $this->subscriptionCode($restaurant);
        $this->travel(2)->days();
        $this->paystack->broken = ['POST /subscription'];
        $this->buy($restaurant, $this->price('growth'));
        $this->assertSame('growth', $this->planCode($restaurant));
        $this->assertSame([], $this->paystack->charging());
        $this->assertNotContains($old, $this->paystack->charging());
        $this->getJson($this->billing($restaurant))->assertJsonPath('subscription.renewal_being_set_up', true);

        $this->paystack->broken = [];
        $this->travel(10)->minutes();
        $this->artisan('billing:reconcile')->assertSuccessful();
        $this->artisan('billing:reconcile')->assertSuccessful();
        $this->assertSame([$this->subscriptionCode($restaurant)], $this->paystack->charging());
        $this->assertSame(2, BillingInvoice::count());
    }

    public function test_a_downgrade_waits_for_renewal_and_can_be_undone(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('growth'));
        $growth = $this->subscriptionCode($restaurant);
        $this->travel(5)->days();

        $quote = $this->quote($restaurant, $this->price('starter'));
        $this->assertSame(['renewal', 0], [$quote['mode'], $quote['amount_due']]);
        $this->assertContains('Kitchen display', $quote['features_lost']);
        $this->assertContains('Online diner payments', $quote['features_lost']);
        $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $this->price('starter')->id, 'amount' => 100000])->assertStatus(409)->assertJsonPath('code', 'takes_effect_at_renewal');
        $change = fn () => $this->postJson($this->billing($restaurant, '/change'), ['price_id' => $this->price('starter')->id])->assertOk()->assertJsonPath('change.confirmed', true);
        $change();
        $this->assertSame('growth', $this->planCode($restaurant));
        $this->assertCount(1, $this->paystack->charging());
        $this->assertNotSame([$growth], $this->paystack->charging());

        $this->postJson($this->billing($restaurant, '/resume'))->assertOk();
        $this->assertSame([$growth], $this->paystack->charging());
        $change();
        $starter = $this->paystack->charging()[0];

        // The lower plan applies on time even though nothing has run yet, and access continues while it is charged.
        $this->travelTo('2027-04-01 10:00:00');
        $this->assertSame('starter', $this->planCode($restaurant));
        $this->assertSame(AccessState::Active, $this->state($restaurant));
        $this->charged($this->paystack->renew($starter))->assertOk();
        $current = $this->account($restaurant)->currentSubscription;
        $this->assertSame(['starter', $starter, '2027-05-01'], [$current->planVersion->plan->code, $current->provider_subscription_code, $current->current_period_end->toDateString()]);
        $this->assertSame([100000, 300000], BillingInvoice::orderBy('amount')->pluck('amount')->all());
        $this->assertSame([$starter], $this->paystack->charging());
    }

    public function test_cancelling_keeps_the_paid_period_and_can_be_reversed(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('growth'));
        $this->postJson($this->billing($restaurant, '/cancel'), ['reason' => 'Closing for winter'])->assertOk()->assertJsonPath('change.type', 'cancellation');
        $this->assertSame([], $this->paystack->charging());
        $this->assertSame(AccessState::Active, $this->state($restaurant));
        $this->postJson($this->billing($restaurant, '/resume'))->assertOk();
        $this->assertCount(1, $this->paystack->charging());
        $this->assertFalse($this->account($restaurant)->currentSubscription->cancel_at_period_end);

        $this->postJson($this->billing($restaurant, '/cancel'))->assertOk();
        $this->travel(32)->days();
        // No grace after a cancellation, with or without the scheduled job.
        $this->assertSame(AccessState::Expired, $this->state($restaurant));
        $this->artisan('billing:reconcile')->assertSuccessful();
        $this->assertSame(AccessState::Expired, $this->state($restaurant));
        $this->buy($restaurant, $this->price('starter'));
        $this->assertSame(AccessState::Active, $this->state($restaurant));
    }

    public function test_a_failed_renewal_gives_grace_to_one_restaurant_and_payment_restores_it(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        [$owner, $failing] = $this->ownerOf('failing');
        $healthy = $this->restaurant($owner, 'healthy');
        $this->buy($failing, $this->price('growth'));
        $this->buy($healthy, $this->price('growth'));
        $old = $this->subscriptionCode($failing);

        $this->travelTo('2027-04-01 09:30:00');
        $this->charged($this->paystack->renew($this->subscriptionCode($healthy)))->assertOk();
        $this->paystack->failRenewal($old);
        $this->deliver('invoice.payment_failed', ['subscription' => ['subscription_code' => $old], 'customer' => $this->paystack->subscriptions[$old]['customer']])->assertOk();
        $this->assertSame(AccessState::Grace, $this->state($failing));
        $this->assertSame('growth', $this->planCode($failing));
        $this->assertSame(AccessState::Active, $this->state($healthy));
        app(LifecycleNotices::class)->run();
        app(LifecycleNotices::class)->run();
        $this->assertSame(1, DB::table('billing_reminders')->where('event', 'renewal_failed')->count());

        $this->travelTo('2027-04-04 09:00:00');
        $quote = $this->quote($failing, $this->price('growth'));
        $this->assertSame(['recover', 300000], [$quote['purpose'], $quote['amount_due']]);
        $this->buy($failing, $this->price('growth'));
        $this->assertSame(AccessState::Active, $this->state($failing));
        // The payment covers the missed period, so grace days are not free.
        $this->assertSame('2027-05-01', $this->account($failing)->currentSubscription->current_period_end->toDateString());
        $this->assertCount(2, $this->paystack->charging());
        $this->assertNotContains($old, $this->paystack->charging());
        $this->assertSame('2027-05-01', $this->account($healthy)->currentSubscription->current_period_end->toDateString());
    }

    public function test_grace_ends_on_its_recorded_date_and_a_missed_webhook_is_reconciled(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('growth'));
        $this->travelTo('2027-04-02 09:30:00');
        $this->assertSame(AccessState::Grace, $this->state($restaurant));
        $this->travelTo('2027-04-08 08:59:59');
        $this->assertSame(AccessState::Grace, $this->state($restaurant));
        $this->travelTo('2027-04-08 09:00:01');
        $this->assertSame(AccessState::Expired, $this->state($restaurant));

        $this->travelTo('2027-04-02 09:30:00');
        $this->paystack->renew($this->subscriptionCode($restaurant));
        $this->artisan('billing:reconcile')->assertSuccessful();
        $this->assertSame(AccessState::Active, $this->state($restaurant));
        $this->assertSame('2027-05-02', $this->account($restaurant)->currentSubscription->current_period_end->toDateString());
    }

    public function test_repeated_and_late_events_converge_on_the_provider_state(): void
    {
        $this->travelTo('2027-03-01 09:00:00');
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->buy($restaurant, $this->price('growth'));
        $code = $this->subscriptionCode($restaurant);
        $this->travelTo('2027-04-01 09:30:00');
        $reference = $this->paystack->renew($code);
        foreach (range(1, 3) as $i) {
            $this->charged($reference)->assertOk();
        }
        $this->deliver('invoice.update', ['customer' => $this->paystack->subscriptions[$code]['customer'], 'transaction' => ['reference' => $reference]])->assertOk();
        // An old failure notice arrives after the successful charge.
        $this->deliver('invoice.payment_failed', ['customer' => $this->paystack->subscriptions[$code]['customer']])->assertOk();

        $this->assertSame(AccessState::Active, $this->state($restaurant));
        $this->assertSame('2027-05-01', $this->account($restaurant)->currentSubscription->current_period_end->toDateString());
        $this->assertSame(2, BillingInvoice::count());
        $this->assertSame(1, Subscription::where('source', 'paystack')->count());

        // Cancelled on Paystack's own page.
        $this->paystack->subscriptions[$code]['status'] = 'non-renewing';
        $this->deliver('subscription.not_renew', $this->paystack->subscriptions[$code])->assertOk();
        $this->getJson($this->billing($restaurant))->assertJsonPath('subscription.cancel_at_period_end', true)->assertJsonPath('change.type', 'cancellation');
    }

    public function test_the_webhook_accepts_only_genuine_recent_signatures(): void
    {
        $body = $this->paystack->event('charge.success', ['reference' => 'unknown', 'customer' => ['customer_code' => 'CUS_x']]);
        $send = fn (array $headers, ?string $content = null) => $this->call('POST', '/api/billing/webhooks/paystack',
            server: $this->transformHeadersToServerVars($headers), content: $content ?? $body)->getStatusCode();
        $this->withHeaders(['x-api-key' => '']);

        $this->assertSame(401, $send([]));
        $this->assertSame(401, $send($this->paystack->sign($body, secret: 'whsec_wrong')));
        $this->assertSame(401, $send($this->paystack->sign($body), $body.' '));
        $this->assertSame(401, $send($this->paystack->sign($body, now()->subSeconds(301)->getTimestamp())));
        $this->assertSame(401, $send(['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_diner_key')]));
        $this->assertSame(0, BillingEvent::count());

        $this->assertSame(200, $send($this->paystack->sign($body)));
        $this->assertSame(200, $send(['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_billing')]));
        $event = BillingEvent::sole();
        $this->assertSame(EventStatus::Unmatched, $event->status);
        $this->assertStringNotContainsString('CUS_x', DB::table('billing_events')->value('payload'));
    }

    public function test_a_failed_event_is_kept_and_retried(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $reference = $this->startCheckout($restaurant, $this->price('starter'));
        $this->paystack->pay($reference);
        $this->paystack->broken = ['GET /transaction/verify/'.$reference];
        $this->charged($reference)->assertOk();
        $this->assertSame(EventStatus::Failed, BillingEvent::sole()->status);
        $this->assertSame(AccessState::Trialing, $this->state($restaurant));

        $this->paystack->broken = [];
        $this->travel(11)->minutes();
        app(BillingReconciler::class)->run();
        $this->assertSame([EventStatus::Processed, 2], [BillingEvent::sole()->status, BillingEvent::sole()->attempts]);
        $this->assertSame('starter', $this->planCode($restaurant));
    }
}
