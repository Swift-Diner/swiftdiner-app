<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\AccessState;
use App\Billing\Enums\CheckoutStatus;
use App\Enums\Role;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Plan;
use App\Models\Billing\Subscription;

class CheckoutTest extends PaystackTestCase
{
    public function test_one_owner_holds_different_plans_at_two_restaurants(): void
    {
        [$owner, $first] = $this->ownerOf('first');
        $second = $this->restaurant($owner, 'second');
        $this->buy($first, $this->price('starter'));
        $this->buy($second, $this->price('pro', 'annually'));

        $this->assertSame('starter', $this->planCode($first));
        $this->assertSame('pro', $this->planCode($second));
        $this->assertNotSame($this->account($first)->provider_customer_code, $this->account($second)->provider_customer_code);
        $this->assertSame('first+restaurant'.$second->id.'@example.test', $this->account($second)->provider_email);
        $this->assertCount(2, $this->paystack->charging());
        $this->getJson($this->billing($first))->assertOk()->assertJsonPath('plan.code', 'starter')->assertJsonCount(1, 'invoices')
            ->assertJsonPath('subscription.price.interval', 'monthly')->assertDontSee('SUB_')->assertDontSee('PLN_')->assertDontSee('CUS_');
        $this->getJson($this->billing($second))->assertJsonPath('plan.code', 'pro')->assertJsonPath('invoices.0.amount', 9000000);
    }

    public function test_only_the_owner_can_manage_billing_and_outsiders_see_nothing(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $reference = $this->startCheckout($restaurant, $this->price('starter'));
        [, $other] = $this->ownerOf('other');

        // Another owner cannot use this restaurant, or read its checkout through their own.
        $this->getJson($this->billing($restaurant))->assertNotFound();
        $this->getJson($this->billing($other, '/checkout/'.$reference))->assertNotFound();
        $this->getJson('/api/billing/checkouts/'.$reference)->assertNotFound();

        foreach ([Role::WAITER, Role::ADMIN] as $i => $role) {
            $member = $this->user("member{$i}@example.test");
            $this->staff($restaurant, $member, $role);
            $this->actAs($member);
            $summary = $this->getJson($this->billing($restaurant))->assertOk()->assertJsonPath('is_owner', false)->assertJsonCount(5, 'usage');
            foreach (['invoices', 'subscription', 'plan', 'contact', 'state'] as $hidden) {
                $summary->assertJsonMissingPath($hidden);
            }
            $price = ['price_id' => $this->price('pro')->id, 'amount' => 900000];
            $this->getJson($this->billing($restaurant, '/plans'))->assertForbidden();
            $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertForbidden();
            foreach (['quote', 'checkout', 'change', 'cancel', 'resume', 'management-link'] as $action) {
                $this->postJson($this->billing($restaurant, '/'.$action), $price)->assertForbidden();
            }
            $this->patchJson($this->billing($restaurant, '/contact'), ['name' => 'x', 'email' => 'x@example.test'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
    }

    public function test_the_current_access_stays_until_payment_is_verified(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $reference = $this->startCheckout($restaurant, $this->price('starter'));
        $this->assertSame(['price' => 'PLN_starter_2_monthly'], ['price' => $this->paystack->calls[array_key_last($this->paystack->calls)][2]['plan']]);

        // Opening the return page proves nothing by itself.
        $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(AccessState::Trialing, $this->state($restaurant));
        $this->assertSame('growth', $this->planCode($restaurant));

        $this->paystack->pay($reference);
        $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertJsonPath('status', 'completed');
        $this->assertSame(AccessState::Active, $this->state($restaurant));
        $this->assertSame('starter', $this->planCode($restaurant));
        $this->assertSame($this->paystack->charging(), [$this->subscriptionCode($restaurant)]);
    }

    public function test_repeated_callbacks_and_webhooks_apply_one_subscription(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $reference = $this->startCheckout($restaurant, $this->price('growth'));
        $this->paystack->pay($reference);
        // The subscription event overtakes the payment event.
        $subscription = array_values($this->paystack->subscriptions)[0];
        $this->deliver('subscription.create', $subscription)->assertOk();
        $this->assertSame(AccessState::Trialing, $this->state($restaurant));
        foreach (range(1, 3) as $i) {
            $this->charged($reference)->assertOk();
            $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertOk();
        }

        $this->assertSame(1, Subscription::where('source', 'paystack')->count());
        $this->assertSame(1, BillingInvoice::count());
        $this->assertSame($subscription['subscription_code'], $this->subscriptionCode($restaurant));
        $this->assertDatabaseCount('billing_events', 2);
        $this->assertDatabaseMissing('billing_events', ['status' => 'failed']);
    }

    public function test_a_payment_that_does_not_match_the_checkout_is_held_for_review(): void
    {
        foreach (['amount' => ['amount' => 100], 'currency' => ['currency' => 'GHS'], 'plan' => ['plan' => 'PLN_starter_2_monthly'], 'reference' => ['reference' => 'someone-elses']] as $case => $change) {
            [, $restaurant] = $this->ownerOf('kitchen-'.$case);
            $reference = $this->startCheckout($restaurant, $this->price('pro'));
            $this->paystack->pay($reference, $change);
            $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertOk()->assertJsonPath('status', 'review');
            $this->assertSame(AccessState::Trialing, $this->state($restaurant), $case);
        }
    }

    public function test_the_accepted_amount_and_price_must_be_current(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $old = $this->price('growth');
        $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $old->id, 'amount' => 1])
            ->assertStatus(409)->assertJson(['code' => 'quote_changed', 'quote' => ['amount_due' => 300000]]);
        $this->publish('growth', 350000);
        $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $old->id, 'amount' => 300000])->assertStatus(409)->assertJsonPath('code', 'plan_unavailable');
        Plan::where('code', 'pro')->update(['retired_at' => now()]);
        $this->postJson($this->billing($restaurant, '/quote'), ['price_id' => $this->price('pro')->id])->assertStatus(409);
        $this->assertSame(0, $this->paystack->count('POST', '/transaction/initialize'));
    }

    public function test_two_paid_checkouts_leave_one_subscription_charging(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $starter = $this->startCheckout($restaurant, $this->price('starter'));
        $growth = $this->startCheckout($restaurant, $this->price('growth'));
        $this->assertSame(CheckoutStatus::Superseded, BillingCheckout::where('reference', $starter)->first()->status);
        $this->paystack->pay($growth);
        $this->charged($growth)->assertOk();
        // The first tab was still open and is paid as well.
        $this->paystack->pay($starter);
        $this->charged($starter)->assertOk();

        $this->assertSame('growth', $this->planCode($restaurant));
        $this->assertSame(CheckoutStatus::Review, BillingCheckout::where('reference', $starter)->first()->status);
        $this->assertSame([$this->subscriptionCode($restaurant)], $this->paystack->charging());
        $this->assertSame(2, BillingInvoice::count());
    }

    public function test_an_unfinished_checkout_is_reused_and_a_provider_outage_changes_nothing(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->assertSame($this->startCheckout($restaurant, $this->price('starter')), $this->startCheckout($restaurant, $this->price('starter')));
        $this->assertSame(1, $this->paystack->count('POST', '/transaction/initialize'));

        $this->paystack->broken = ['POST /transaction/initialize'];
        $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $this->price('pro')->id, 'amount' => 900000])
            ->assertStatus(503)->assertJsonPath('code', 'billing_provider_unavailable');
        $this->assertSame(AccessState::Trialing, $this->state($restaurant));
        config(['billing.paystack.secret_key' => null]);
        $this->postJson($this->billing($restaurant, '/checkout'), ['price_id' => $this->price('pro')->id, 'amount' => 900000])->assertStatus(503);
    }

    public function test_an_owner_starts_one_trial_from_billing_and_others_cannot(): void
    {
        [$owner, $restaurant] = $this->ownerOf('kitchen');
        $second = $this->restaurant($owner, 'second');
        $this->withoutBilling($restaurant);
        $this->withoutBilling($second);
        $this->qrOrder($restaurant, $this->table($restaurant), $this->item($restaurant), 'before-billing-0001')->assertCreated();
        \DB::table('usage_periods')->delete();
        $waiter = $this->user('waiter@example.test');
        $this->staff($restaurant, $waiter);

        $this->actAs($waiter);
        $this->postJson($this->billing($restaurant, '/trial'))->assertForbidden();
        $this->getJson($this->billing($restaurant))->assertOk()->assertJsonMissingPath('trial_offer');
        $this->actAs($this->user('outsider@example.test'));
        $this->postJson($this->billing($restaurant, '/trial'))->assertNotFound();

        $this->actAs($owner);
        $this->getJson($this->billing($restaurant))->assertOk()->assertJsonPath('state', 'unmanaged')->assertJsonPath('trial_offer', ['plan_code' => 'growth', 'plan' => 'Growth', 'days' => 14]);
        $this->postJson($this->billing($restaurant, '/trial'))->assertCreated();
        $this->assertSame([AccessState::Trialing, 'growth', 1], [$this->state($restaurant), $this->planCode($restaurant), $this->usage($restaurant)]);
        // A restaurant from before billing is not blocked by joining it.
        $this->assertSame('report', $this->account($restaurant)->enforcement->value);

        foreach ([$restaurant, $second] as $target) {
            $this->getJson($this->billing($target))->assertOk()->assertJsonPath('trial_offer', null);
            $this->postJson($this->billing($target, '/trial'))->assertStatus(409)->assertJsonPath('code', 'trial_unavailable');
        }
        $this->assertDatabaseCount('trial_claims', 1);
    }

    public function test_a_trial_needs_a_verified_owner_and_a_restaurant_that_never_had_a_plan(): void
    {
        $unverified = $this->user('new@example.test', false);
        $restaurant = $this->restaurant($unverified, 'unverified');
        $this->actAs($unverified);
        $this->postJson($this->billing($restaurant, '/trial'))->assertStatus(409);

        $unverified->forceFill(['restaurant_email_verified_at' => now()])->save();
        $this->onPlan($restaurant, 'starter', now()->addDay());
        $this->postJson($this->billing($restaurant, '/trial'))->assertStatus(409);
        $this->assertSame('starter', $this->planCode($restaurant));
        $this->assertDatabaseCount('trial_claims', 0);
    }

    public function test_a_restaurant_from_before_billing_can_subscribe_even_after_leaving_checkout_for_the_trial(): void
    {
        [, $restaurant] = $this->ownerOf('kitchen');
        $this->withoutBilling($restaurant);
        $reference = $this->startCheckout($restaurant, $this->price('starter', 'annually'));
        $this->postJson($this->billing($restaurant, '/trial'))->assertCreated();
        $this->assertSame('growth', $this->planCode($restaurant));

        $this->paystack->pay($reference);
        $this->getJson($this->billing($restaurant, '/checkout/'.$reference))->assertOk()->assertJsonPath('status', 'completed');
        $this->assertSame([AccessState::Active, 'starter'], [$this->state($restaurant), $this->planCode($restaurant)]);
        $this->assertEqualsWithDelta(365, now()->diffInDays($this->account($restaurant)->currentSubscription->current_period_end), 1);
        $this->assertCount(1, $this->paystack->charging());
    }
}
