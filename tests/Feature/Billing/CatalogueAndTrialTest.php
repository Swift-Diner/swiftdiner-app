<?php

namespace Tests\Feature\Billing;

use App\Billing\Catalogue\PlanCatalogue;
use App\Billing\Enums\SubscriptionSource;
use App\Enums\Role;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use Database\Seeders\PlanCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class CatalogueAndTrialTest extends BillingTestCase
{
    public function test_seeding_again_preserves_versions_limits_and_prices(): void
    {
        $snapshot = fn () => [DB::table('plans')->get(), DB::table('plan_versions')->get(), DB::table('plan_prices')->get(), DB::table('plan_limits')->get(), DB::table('plan_features')->get()];
        $before = $snapshot();
        $this->seed(PlanCatalogueSeeder::class);

        $this->assertEquals($before, $snapshot());
        $growth = Plan::where('code', 'growth')->firstOrFail()->currentVersion();
        $this->assertSame(['branches' => 5, 'staff_seats' => 20, 'dining_tables' => 150, 'menu_items' => 1000, 'monthly_orders' => 5000], $growth->limitMap());
        $this->assertTrue($growth->featureMap()['pos']);
        $this->assertFalse($growth->featureMap()['consolidated_reports']);
        $this->assertSame([], array_filter(Plan::where('code', 'starter')->firstOrFail()->currentVersion()->featureMap()));
    }

    public function test_seeded_prices_are_shown_at_once_and_payable_after_linking(): void
    {
        $owner = $this->user('owner@example.test');
        $restaurant = $this->restaurant($owner, 'kitchen');
        $this->actAs($owner);
        $url = "/api/restaurants/{$restaurant->id}/billing";
        $plans = $this->getJson($url.'/plans')->assertOk()->json('plans');
        $this->assertSame([[1500000, 15000000], [4500000, 45000000], [12000000, 120000000]], array_map(fn ($plan) => array_column($plan['prices'], 'amount'), $plans));
        $this->assertSame(['monthly', 'annually'], array_column($plans[0]['prices'], 'interval'));
        $order = ['price_id' => $plans[0]['prices'][1]['id'], 'amount' => 15000000];
        $this->postJson($url.'/quote', $order)->assertOk()->assertJsonPath('quote.payable', false)->assertJsonPath('quote.amount_due', 15000000);
        $this->postJson($url.'/checkout', $order)->assertStatus(409)->assertJsonPath('code', 'payment_not_ready');

        config(['billing.paystack.secret_key' => null]);
        $this->artisan('billing:link-prices')->assertFailed();
        $paystack = new FakePaystack;
        $question = 'Create these plans in Paystack (test mode)? Owners can then pay these prices.';
        $this->artisan('billing:link-prices')->expectsConfirmation($question, 'no')->assertFailed();
        $this->assertSame([], $paystack->plans);
        $this->artisan('billing:link-prices')->expectsConfirmation($question, 'yes')->assertSuccessful();
        $this->artisan('billing:link-prices')->assertSuccessful();
        $this->assertCount(6, $paystack->plans);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'plan.price_linked', 'result' => 'succeeded']);
        $this->postJson($url.'/quote', $order)->assertOk()->assertJsonPath('quote.payable', true);
        $this->postJson($url.'/checkout', $order)->assertCreated();
        // The link itself is as fixed as the price.
        $this->expectException(LogicException::class);
        PlanPrice::first()->update(['provider_plan_code' => 'PLN_other']);
    }

    public function test_seeding_prices_an_unpriced_catalogue_and_leaves_drafts_alone(): void
    {
        DB::table('plan_prices')->delete();
        $starter = Plan::where('code', 'starter')->firstOrFail();
        app(PlanCatalogue::class)->draft($starter);
        $before = Plan::where('code', 'growth')->firstOrFail()->currentVersion();
        $this->seed(PlanCatalogueSeeder::class);

        $this->assertDatabaseCount('plan_prices', 4);
        $this->assertSame(PlanVersion::DRAFT, $starter->versions()->orderByDesc('version')->value('status'));
        $growth = Plan::where('code', 'growth')->firstOrFail()->currentVersion();
        $this->assertSame([2, $before->limitMap(), $before->featureMap()], [$growth->version, $growth->limitMap(), $growth->featureMap()]);
    }

    public function test_published_versions_and_their_parts_cannot_change(): void
    {
        $version = PlanVersion::where('status', PlanVersion::PUBLISHED)->firstOrFail();
        foreach ([
            fn () => $version->update(['version' => 9]),
            fn () => $version->delete(),
            fn () => $version->limits->first()->update(['value' => 999999]),
            fn () => $version->features->first()->delete(),
            fn () => $version->prices()->create(['interval' => 'monthly', 'currency' => 'NGN', 'amount' => 1]),
        ] as $change) {
            try {
                $change();
                $this->fail('A published version changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_the_first_restaurant_of_a_verified_owner_gets_the_trial(): void
    {
        $owner = $this->user('owner@example.test');
        $first = $this->restaurant($owner, 'first');
        $second = $this->restaurant($owner, 'second');

        $trial = $this->account($first)->currentSubscription;
        $this->assertSame(SubscriptionSource::Trial, $trial->source);
        $this->assertSame('growth', $trial->planVersion->plan->code);
        $this->assertEqualsWithDelta(14, now()->diffInDays($trial->trial_ends_at), 0.01);
        $this->assertNull($this->account($second)->currentSubscription);
        $this->assertDatabaseCount('trial_claims', 1);

        // Unverified owners are provisioned without a trial.
        $this->assertNull($this->account($this->restaurant($this->user('new@example.test', false), 'unverified'))->currentSubscription);
    }

    public function test_a_claim_made_by_a_simultaneous_creation_leaves_this_restaurant_without_a_trial(): void
    {
        $owner = $this->user('owner@example.test');
        $other = $this->restaurant($this->user('other@example.test', false), 'other');
        DB::table('trial_claims')->insert(['user_id' => $owner->id, 'restaurant_id' => $other->id, 'claimed_at' => now()]);

        $restaurant = $this->restaurant($owner, 'raced');
        $this->assertNull($this->account($restaurant)->currentSubscription);
        $this->assertSame(1, $restaurant->memberships()->where('role_id', Role::ADMIN)->count());
    }

    public function test_being_staff_elsewhere_keeps_the_trial_and_a_transfer_keeps_the_subscription(): void
    {
        $owner = $this->user('owner@example.test');
        $colleague = $this->user('colleague@example.test');
        $restaurant = $this->restaurant($owner, 'shared');
        $this->staff($restaurant, $colleague, Role::BRANCH_MANAGER);
        $this->assertNotNull($this->account($this->restaurant($colleague, 'own-place'))->currentSubscription);

        $before = $this->account($restaurant)->currentSubscription->only(['id', 'trial_ends_at', 'plan_version_id']);
        $this->actAs($owner);
        $member = $restaurant->memberships()->where('user_id', $colleague->id)->value('id');
        $this->postJson("/api/restaurants/{$restaurant->id}/team/{$member}/transfer", ['password' => 'example-password'])->assertOk();

        $account = $this->account($restaurant);
        $this->assertEquals($before, $account->currentSubscription->only(['id', 'trial_ends_at', 'plan_version_id']));
        $this->assertSame('colleague@example.test', $account->contact_email);
        $this->assertNotNull($account->contact_review_required_at);
        // Giving a restaurant away does not make its former owner eligible again.
        $this->assertNull($this->account($this->restaurant($owner, 'another'))->currentSubscription);
    }
}
