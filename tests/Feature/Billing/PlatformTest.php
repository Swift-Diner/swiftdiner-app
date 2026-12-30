<?php

namespace Tests\Feature\Billing;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\EventStatus;
use App\Billing\Enums\Limit;
use App\Enums\Role;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanVersion;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformStaff;
use App\Models\Restaurant;
use App\Models\User;
use App\Platform\PlatformRole;
use App\Platform\Totp;
use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use LogicException;

class PlatformTest extends PaystackTestCase
{
    private const REASON = ['reason' => 'Requested in ticket 42'];

    private Restaurant $restaurant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->restaurant = $this->restaurant($this->owner, 'kitchen');
    }

    public function test_totp_matches_the_published_vectors_and_refuses_replays(): void
    {
        $totp = new Totp;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 20000000000 => '353130'] as $time => $code) {
            $this->assertSame(intdiv($time, 30), $totp->match($secret, $code, null, $time));
        }
        $this->assertNull($totp->match($secret, '287082', 1, 59));
        $this->assertNull($totp->match($secret, '287082', null, 59 + 90));
        $this->assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/', $totp->newSecret());
    }

    public function test_every_platform_route_refuses_restaurant_users_and_unverified_sign_ins(): void
    {
        $admin = $this->user('admin@example.test');
        $this->staff($this->restaurant, $admin, Role::ADMIN);
        $staff = $this->user('colleague@example.test');
        PlatformStaff::create(['user_id' => $staff->id, 'role' => PlatformRole::Administrator, 'totp_secret' => 'GEZDGNBVGY3TQOJQ', 'totp_confirmed_at' => now()]);
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RouteInstance $route) => str_starts_with($route->uri(), 'api/platform/'));
        $this->assertGreaterThan(35, $routes->count());

        foreach ($routes as $route) {
            $method = $route->methods()[0];
            $path = '/'.preg_replace('/\{[^}]+\}/', (string) $this->restaurant->id, $route->uri());
            foreach ([$this->owner, $admin] as $user) {
                $this->signIn($user)->json($method, $path, self::REASON, ['X-Restaurant-Id' => $this->restaurant->id])->assertForbidden()->assertJsonMissingPath('code');
            }
            $this->flushHeaders()->withHeader('x-api-key', 'test-client');
            $this->app['auth']->forgetGuards();
            $this->json($method, $path)->assertUnauthorized();
            if (!preg_match('#/(session|mfa/\w+)$#', $path)) {
                $this->signIn($staff)->json($method, $path, self::REASON)->assertForbidden()->assertJsonPath('code', 'mfa_required');
            }
        }
    }

    public function test_two_step_sign_in_is_optional_and_binding_once_turned_on(): void
    {
        $user = $this->user('first@example.test');
        $this->artisan('make:admin')->expectsQuestion('Email', 'first@example.test')
            ->expectsConfirmation('first already uses first@example.test. Give this account full platform access?', 'yes')->assertSuccessful();
        $this->assertStringStartsWith('console:', PlatformAuditLog::sole()->actor_label);

        // Without it, every action the role allows works, including while a set-up is unfinished.
        $suspend = "/api/platform/restaurants/{$this->restaurant->id}/suspend";
        $restore = "/api/platform/restaurants/{$this->restaurant->id}/restore";
        $this->signIn($user)->getJson('/api/platform/overview')->assertOk();
        $this->getJson('/api/platform/session')->assertJsonPath('mfa.enrolled', false);
        $this->postJson($suspend, self::REASON)->assertOk();
        $this->postJson('/api/platform/mfa/disable', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/api/platform/mfa/enrol', ['password' => 'wrong-password'])->assertStatus(422);
        $secret = $this->postJson('/api/platform/mfa/enrol', ['password' => 'example-password'])->assertOk()->json('secret');
        $this->postJson('/api/platform/mfa/confirm', ['code' => '000000'])->assertStatus(422);
        $this->postJson($restore, self::REASON)->assertOk();
        $code = (new Totp)->code($secret);
        $recovery = $this->postJson('/api/platform/mfa/confirm', ['code' => $code])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $recovery);
        $this->getJson('/api/platform/overview')->assertOk();
        $this->assertStringNotContainsString($secret, DB::table('platform_staff')->value('totp_secret'));

        // A second sign-in has to pass its own check, and an old code does not work twice.
        $this->signIn($user)->getJson('/api/platform/overview')->assertJsonPath('code', 'mfa_required');
        $this->postJson('/api/platform/mfa/verify', ['code' => $code])->assertStatus(422);
        $this->postJson('/api/platform/mfa/verify', ['code' => $recovery[0]])->assertOk();
        $this->getJson('/api/platform/overview')->assertOk();
        $this->signIn($user)->postJson('/api/platform/mfa/verify', ['code' => $recovery[0]])->assertStatus(422);

        // Sensitive changes need a recent check, and access ends with the working day.
        $this->travel(31)->seconds();
        $this->postJson('/api/platform/mfa/verify', ['code' => (new Totp)->code($secret)])->assertOk();
        $this->travel(11)->minutes();
        $this->postJson($suspend, self::REASON)->assertForbidden()->assertJsonPath('code', 'mfa_fresh_required');
        $this->getJson('/api/platform/overview')->assertOk();
        $this->travel(12)->hours();
        $this->getJson('/api/platform/overview')->assertJsonPath('code', 'mfa_required');

        // Turning it off takes a code. Afterwards nothing of the old set-up works or remains.
        $this->postJson('/api/platform/mfa/disable', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/api/platform/mfa/disable')->assertStatus(422);
        $this->getJson('/api/platform/overview')->assertJsonPath('code', 'mfa_required');
        $this->postJson('/api/platform/mfa/disable', ['code' => $recovery[1]])->assertOk();
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'staff.mfa_disabled', 'result' => 'succeeded', 'actor_id' => $user->id]);
        $this->assertDatabaseHas('platform_staff', ['user_id' => $user->id, 'totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null, 'recovery_codes' => null]);
        $this->assertDatabaseCount('platform_verifications', 0);
        $this->postJson($suspend, self::REASON)->assertOk();
        $this->postJson('/api/platform/mfa/verify', ['code' => $recovery[2]])->assertStatus(422);
        $this->assertNotSame($secret, $this->postJson('/api/platform/mfa/enrol', ['password' => 'example-password'])->assertOk()->json('secret'));
    }

    public function test_make_admin_creates_an_administrator_without_an_account(): void
    {
        [$password, $repeat] = ['Password, at least 8 characters', 'Repeat the password'];
        $this->artisan('make:admin', ['--no-interaction' => true])->assertFailed();
        $this->assertSame(0, PlatformStaff::count());

        // Every answer is asked for again until it is valid.
        $this->artisan('make:admin')->expectsQuestion('Email', 'not-an-address')->expectsQuestion('Email', 'Boss@Example.test')
            ->expectsQuestion('Name', '')->expectsQuestion('Name', 'Bo Boss')->expectsQuestion($password, 'short')
            ->expectsQuestion($password, 'chosen-password')->expectsQuestion($repeat, 'another-password')
            ->expectsQuestion($password, 'chosen-password')->expectsQuestion($repeat, 'chosen-password')->assertSuccessful();
        $this->assertSame(['staff.assigned', 'user.created'], PlatformAuditLog::pluck('action')->sort()->values()->all());
        $this->assertStringNotContainsString('chosen-password', PlatformAuditLog::all()->toJson());
        $login = $this->postJson('/api/auth/login', ['email' => 'boss@example.test', 'password' => 'chosen-password'])->assertCreated()
            ->assertJsonPath('platform_staff', true)->assertJsonPath('restaurants', [])->assertJsonPath('legacy_dashboard', false);
        $this->withToken($login->json('token'))->getJson('/api/platform/staff')->assertOk();
        $this->postJson('/api/auth/signup/workspace', ['name' => 'Copy', 'email' => 'BOSS@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password'])->assertStatus(422);

        // An address that is taken never gets a second account, and an existing one keeps its password.
        $owner = 'owner already uses owner@example.test. Give this account full platform access?';
        $this->artisan('make:admin')->expectsQuestion('Email', 'owner@example.test')->expectsConfirmation($owner, 'no')->assertFailed();
        $this->assertSame(1, PlatformStaff::count());
        $this->artisan('make:admin')->expectsQuestion('Email', 'owner@example.test')->expectsConfirmation($owner, 'yes')->assertSuccessful();
        $this->user('unverified@example.test', false);
        $this->user('gone@example.test')->delete();
        foreach (['unverified@example.test', 'gone@example.test'] as $email) {
            $this->artisan('make:admin')->expectsQuestion('Email', $email)->assertFailed();
        }
        $this->assertSame(2, PlatformStaff::count());
    }

    public function test_wrong_codes_lock_the_check(): void
    {
        $staff = $this->staffMember(PlatformRole::Support);
        foreach (range(1, 10) as $i) {
            $this->travel(7)->seconds();
            $this->postJson('/api/platform/mfa/verify', ['code' => '000000'])->assertStatus(422);
        }
        $this->travel(61)->seconds();
        $this->postJson('/api/platform/mfa/verify', ['code' => (new Totp)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'Too many wrong codes. Try again in an hour.');
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'staff.mfa_locked', 'actor_id' => $staff->id]);
    }

    public function test_support_can_look_but_not_change(): void
    {
        $this->actAs($this->owner);
        $this->buy($this->restaurant, $this->price('growth'));
        $invoice = BillingInvoice::sole();
        $draft = app(\App\Billing\Catalogue\PlanCatalogue::class)->draft(Plan::where('code', 'pro')->first());
        $this->staffMember(PlatformRole::Support);

        $details = $this->getJson("/api/platform/restaurants/{$this->restaurant->id}")->assertOk()->assertJsonPath('plan_code', 'growth');
        foreach (['SUB_', 'token-', 'CUS_', 'AUTH_', 'checkout.paystack.com'] as $secret) {
            $details->assertDontSee($secret);
        }
        $this->getJson('/api/platform/users?search=owner')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/platform/restaurants?status=active&plan=growth&search=kitch')->assertJsonPath('total', 1);
        $this->getJson('/api/platform/restaurants?status=trialing')->assertJsonPath('total', 0);
        $id = $this->restaurant->id;
        foreach ([
            "plan-versions/{$draft->id}/publish", "restaurants/{$id}/overrides", "invoices/{$invoice->id}/refund", "restaurants/{$id}/suspend", "restaurants/{$id}/cancel",
            "restaurants/{$id}/trial", "users/{$this->owner->id}/suspend", "users/{$this->owner->id}/recovery", "users/{$this->owner->id}/revoke-sessions", 'staff',
        ] as $path) {
            $this->postJson('/api/platform/'.$path, self::REASON)->assertForbidden()->assertJsonPath('message', 'Your role does not allow this action.');
        }
        $this->getJson('/api/platform/audit')->assertForbidden();
        $this->assertSame(0, PlatformAuditLog::where('result', '!=', 'failed')->count());
    }

    public function test_extra_rights_are_limited_and_administrators_cannot_change_their_own(): void
    {
        $admin = $this->staffMember(PlatformRole::Administrator);
        $helper = $this->user('helper@example.test');
        $assign = fn (array $data) => $this->postJson('/api/platform/staff', $data + self::REASON);
        $assign(['email' => 'helper@example.test', 'role' => 'support', 'extra_permissions' => ['platform.plans.publish']])->assertStatus(422);
        $assign(['email' => 'helper@example.test', 'role' => 'support', 'extra_permissions' => ['platform.users.recover']])->assertOk();
        $assign(['email' => $admin->email, 'role' => 'support'])->assertStatus(422);
        $staffId = PlatformStaff::where('user_id', $admin->id)->value('id');
        $this->postJson("/api/platform/staff/{$staffId}/revoke", self::REASON)->assertStatus(422);

        // A stored permission outside the allowed list grants nothing.
        PlatformStaff::where('user_id', $helper->id)->first()->update(['extra_permissions' => ['platform.staff.manage', 'platform.users.recover']]);
        $this->assertSame(['platform.view', 'platform.users.recover'], PlatformStaff::where('user_id', $helper->id)->first()->permissionNames());
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'staff.assigned', 'actor_id' => $admin->id, 'target_id' => $helper->id, 'reason' => 'Requested in ticket 42']);
    }

    public function test_suspending_one_restaurant_leaves_the_owners_other_restaurant_working(): void
    {
        $other = $this->restaurant($this->owner, 'other');
        $this->onPlan($other, 'growth');
        $this->staffMember(PlatformRole::Administrator);
        $url = "/api/platform/restaurants/{$this->restaurant->id}";
        $this->postJson($url.'/suspend', [])->assertStatus(422);
        $response = $this->postJson($url.'/suspend', self::REASON + ['support_contact' => 'help@example.test'])->assertOk();

        $this->actAs($this->owner);
        $this->posOrder($this->restaurant, $this->item($this->restaurant), 'suspended-key-00001')->assertForbidden()->assertJsonPath('code', 'restaurant_suspended');
        $this->posOrder($other, $this->item($other), 'other-place-key-0001')->assertCreated();
        $this->getJson($this->billing($this->restaurant))->assertJsonPath('suspended', true)->assertJsonPath('state', 'trialing')->assertDontSee('ticket 42');

        $this->staffMember(PlatformRole::Administrator, 'second@example.test');
        $this->postJson($url.'/restore', self::REASON)->assertOk();
        $this->actAs($this->owner);
        $this->posOrder($this->restaurant, $this->item($this->restaurant, 'Rice'), 'restored-key-000001')->assertCreated();
        $log = PlatformAuditLog::where('action', 'restaurant.suspended')->sole();
        $this->assertSame([$this->restaurant->id, 'Requested in ticket 42', $response->headers->get('X-Correlation-Id')], [$log->restaurant_id, $log->reason, $log->correlation_id]);
        foreach ([fn () => $log->update(['reason' => 'x']), fn () => $log->delete()] as $change) {
            try {
                $change();
                $this->fail('An audit record changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_suspended_account_is_signed_out_everywhere_until_staff_restore_it(): void
    {
        Mail::fake();
        $ownerToken = $this->owner->createToken('auth_token')->plainTextToken;
        $this->staffMember(PlatformRole::Administrator);
        $url = "/api/platform/users/{$this->owner->id}";
        $this->postJson($url.'/recovery', self::REASON)->assertOk()->assertJsonMissingPath('code');
        $this->assertDatabaseHas('password_resets', ['email' => 'owner@example.test']);
        $this->postJson($url.'/suspend', self::REASON)->assertOk();

        $this->assertSame(0, $this->owner->tokens()->count());
        $this->owner->refresh()->update(['status' => 5]);
        $this->assertSame(10, $this->owner->refresh()->status);
        $this->postJson('/api/auth/login', ['email' => 'owner@example.test', 'password' => 'example-password'])->assertStatus(400);
        $this->postJson('/api/refresh-token', ['token' => $ownerToken])->assertStatus(422);
        $late = $this->owner->createToken('late')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($late)->getJson('/api/profile')->assertUnauthorized();

        $this->staffMember(PlatformRole::Administrator, 'second@example.test');
        $this->postJson($url.'/restore', self::REASON)->assertOk();
        $this->assertSame(5, $this->owner->refresh()->status);
    }

    public function test_staff_manage_trials_plans_overrides_usage_and_refunds_with_an_audit_trail(): void
    {
        $this->staffMember(PlatformRole::Administrator);
        $url = "/api/platform/restaurants/{$this->restaurant->id}";
        $service = app(EntitlementService::class);
        $this->postJson($url.'/trial', self::REASON + ['ends_at' => now()->addDays(3)->toIso8601String()])->assertStatus(422);
        $this->postJson($url.'/trial', self::REASON + ['ends_at' => now()->addDays(30)->toIso8601String()])->assertOk();
        $this->assertEqualsWithDelta(30, now()->diffInDays($service->for($this->restaurant->id)->accessEndsAt), 0.01);

        $this->postJson($url.'/overrides', self::REASON + ['kind' => 'limit', 'key' => 'branches', 'value' => 9])->assertStatus(422);
        $this->postJson($url.'/overrides', self::REASON + ['kind' => 'feature', 'key' => 'branches', 'value' => 1, 'expires_at' => now()->addWeek()->toIso8601String()])->assertStatus(422);
        $override = $this->postJson($url.'/overrides', self::REASON + ['kind' => 'limit', 'key' => 'branches', 'value' => 9, 'expires_at' => now()->addWeek()->toIso8601String()])->assertCreated()->json('id');
        $this->assertSame([9, 20], [$service->for($this->restaurant->id)->limit(Limit::Branches), $service->for($this->restaurant->id)->limit(Limit::StaffSeats)]);
        $this->postJson('/api/platform/overrides/'.$override.'/revoke', self::REASON)->assertOk();
        $this->assertSame(5, $service->for($this->restaurant->id)->limit(Limit::Branches));
        $this->postJson($url.'/usage', self::REASON + ['used' => 12])->assertOk();
        $this->assertSame(12, $this->usage($this->restaurant));
        $this->assertDatabaseHas('usage_corrections', ['previous' => 0, 'corrected' => 12, 'reason' => 'Requested in ticket 42']);

        $this->postJson($url.'/assign', self::REASON + ['plan' => 'pro', 'ends_at' => now()->addDays(60)->toIso8601String()])->assertOk();
        $this->assertSame('pro', $this->planCode($this->restaurant));
        $this->actAs($this->owner);
        $this->buy($this->restaurant, $this->price('growth'));
        $this->staffMember(PlatformRole::Administrator, 'second@example.test');
        $this->postJson($url.'/assign', self::REASON + ['plan' => 'pro', 'ends_at' => now()->addDays(60)->toIso8601String()])->assertStatus(422);

        $invoice = BillingInvoice::sole();
        $refund = fn (int $amount) => $this->postJson("/api/platform/invoices/{$invoice->id}/refund", self::REASON + ['amount' => $amount]);
        $refund(100000)->assertCreated();
        $refund(200001)->assertStatus(409)->assertJsonPath('refundable', 200000);
        $this->paystack->refunds[0]['status'] = 'processed';
        $this->deliver('refund.processed', ['transaction_reference' => $invoice->provider_reference])->assertOk();
        $this->assertSame(100000, $invoice->refresh()->refunded_amount);
        $this->assertSame(AccessState::Active, $this->state($this->restaurant));

        $this->postJson($url.'/cancel', self::REASON)->assertOk();
        $this->assertSame([], $this->paystack->charging());
        $this->postJson($url.'/undo-change', self::REASON)->assertOk();
        $this->assertCount(1, $this->paystack->charging());
        $actions = PlatformAuditLog::where('restaurant_id', $this->restaurant->id)->where('result', 'succeeded')->pluck('action')->unique()->values()->all();
        foreach (['subscription.trial_extended', 'override.granted', 'override.revoked', 'usage.corrected', 'subscription.assigned', 'invoice.refund_requested', 'subscription.cancelled', 'subscription.change_undone'] as $action) {
            $this->assertContains($action, $actions);
        }
        // The accepted refund and the refused one each leave a request and a result.
        $this->getJson('/api/platform/audit?action=refund&restaurant_id='.$this->restaurant->id)->assertOk()->assertJsonPath('total', 4)
            ->assertJsonPath('data.0.result', 'failed')->assertJsonPath('data.1.result', 'requested')->assertJsonPath('data.2.result', 'succeeded');
        $this->getJson('/api/platform/overview')->assertOk()->assertJsonPath('restaurants.paying', 1)->assertJsonPath('recurring_revenue.0.monthly_amount', 300000);
    }

    public function test_publishing_checks_paystack_and_a_new_version_reaches_subscribers_only_by_migration(): void
    {
        $this->actAs($this->owner);
        $this->buy($this->restaurant, $this->price('growth'));
        $old = $this->price('growth');
        $this->staffMember(PlatformRole::Administrator);
        $plan = Plan::where('code', 'growth')->firstOrFail();
        $draft = $this->postJson("/api/platform/plans/{$plan->id}/draft")->assertCreated()->json();
        $this->paystack->plan('PLN_new_month', 'monthly', 400000);
        $this->paystack->plan('PLN_new_year', 'annually', 4000000);
        $save = fn (int $monthly, array $limits = []) => $this->putJson("/api/platform/plan-versions/{$draft['id']}", [
            'features' => $draft['features'], 'limits' => $limits + $draft['limits'], 'prices' => [
                ['interval' => 'monthly', 'currency' => 'NGN', 'amount' => $monthly, 'provider_plan_code' => 'PLN_new_month'],
                ['interval' => 'annually', 'currency' => 'NGN', 'amount' => 4000000, 'provider_plan_code' => 'PLN_new_year'],
            ],
        ]);
        $publish = fn () => $this->postJson("/api/platform/plan-versions/{$draft['id']}/publish", self::REASON);
        $publish()->assertStatus(422);
        $save(399999)->assertOk();
        $publish()->assertStatus(422)->assertJsonPath('errors.version.0', 'Paystack plan PLN_new_month does not match the monthly NGN price.');
        $save(400000, ['branches' => -1])->assertStatus(422);
        $save(400000, ['branches' => 6])->assertOk();
        $publish()->assertOk();
        $save(1)->assertStatus(422);

        // The subscriber keeps the old version and price until an approved migration takes effect.
        $this->assertSame(5, app(EntitlementService::class)->for($this->restaurant->id)->limit(Limit::Branches));
        $preview = $this->getJson("/api/platform/plan-versions/{$old->plan_version_id}/migration")->assertOk()->assertJsonPath('eligible', 1);
        $this->assertSame([300000, 400000], [$preview->json('restaurants.0.from.amount'), $preview->json('restaurants.0.to.amount')]);
        $this->postJson("/api/platform/plan-versions/{$old->plan_version_id}/migration", self::REASON + ['expected' => 2])->assertStatus(422);
        $this->postJson("/api/platform/plan-versions/{$old->plan_version_id}/migration", self::REASON + ['expected' => 1])->assertOk();
        $this->assertSame(5, app(EntitlementService::class)->for($this->restaurant->id)->limit(Limit::Branches));
        $this->assertCount(1, $this->paystack->charging());
        $this->travel(32)->days();
        $this->assertSame(6, app(EntitlementService::class)->for($this->restaurant->id)->limit(Limit::Branches));
        $this->assertSame([300000, PlanVersion::PUBLISHED], [$old->refresh()->amount, $old->version->status]);
        $this->assertSame(300000, BillingInvoice::sole()->amount);
    }

    public function test_billing_lists_match_the_overview(): void
    {
        $this->actAs($this->owner);
        $trial = $this->restaurant($this->user('trial@example.test'), 'trial-kitchen');
        $reference = $this->buy($this->restaurant, $this->price('growth'));
        $abandoned = $this->startCheckout($this->restaurant($this->owner, 'second-kitchen'), $this->price('starter'));
        $this->staffMember(PlatformRole::Support);
        $list = fn (string $path) => $this->getJson("/api/platform/{$path}")->assertOk();

        $list('subscriptions')->assertJsonPath('total', 2);
        $list('subscriptions?source=paystack')->assertJsonPath('total', 1)->assertJsonPath('data.0.restaurant_id', $this->restaurant->id)
            ->assertJsonPath('data.0.plan', 'Growth')->assertJsonPath('data.0.price.amount', 300000)->assertJsonPath('data.0.state', 'active');
        $list('subscriptions?status=trialing&plan=growth&search=trial-kit')->assertJsonPath('total', 1)->assertJsonPath('data.0.restaurant_id', $trial->id);
        $list('subscriptions?status=active&search=trial-kit')->assertJsonPath('total', 0);
        $this->getJson('/api/platform/subscriptions?focus=everything')->assertStatus(422);

        $list('invoices')->assertJsonPath('total', 1)->assertJsonPath('data.0.amount', 300000)->assertJsonPath('data.0.restaurant', $this->restaurant->name)
            ->assertJsonMissingPath('data.0.provider_invoice_code');
        $list('invoices?status=refunded')->assertJsonPath('total', 0);
        $list('invoices?to='.now()->subDays(2)->toDateString())->assertJsonPath('total', 0);
        $list('checkouts?status=pending')->assertJsonPath('total', 1)->assertJsonPath('data.0.reference', $abandoned)->assertJsonMissingPath('data.0.authorization_url');
        $list('checkouts?search='.$reference)->assertJsonPath('total', 1)->assertJsonPath('data.0.status', 'completed');

        PlatformStaff::query()->update(['totp_confirmed_at' => null]);
        $this->travel(10)->days();
        $overview = $list('overview');
        foreach (['trial_ending' => 'restaurants.trials_ending', 'renewing' => 'restaurants.renewals_due', 'cancelling' => 'restaurants.cancellations', 'setup' => 'health.renewals_not_set_up'] as $focus => $count) {
            $list("subscriptions?focus={$focus}")->assertJsonPath('total', $overview->json($count));
        }
        $this->assertSame(1, $overview->json('restaurants.trials_ending'));
        $this->assertSame(['code' => 'growth', 'name' => 'Growth', 'trial' => 1, 'paystack' => 1, 'platform' => 0], collect($overview->json('plans'))->firstWhere('code', 'growth'));
        $this->assertSame('second-kitchen', $overview->json('newest.0.slug'));
    }

    public function test_an_event_is_retried_from_its_stored_record(): void
    {
        $this->actAs($this->owner);
        $reference = $this->startCheckout($this->restaurant, $this->price('starter'));
        $this->paystack->pay($reference);
        $this->paystack->broken = ['GET /transaction/verify/'.$reference];
        $this->charged($reference);
        $this->paystack->broken = [];
        $this->staffMember(PlatformRole::BillingOperator);
        $event = BillingEvent::sole();
        $this->getJson('/api/platform/events?status=failed')->assertOk()->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.payload');
        $this->postJson("/api/platform/events/{$event->id}/retry", self::REASON)->assertOk()->assertJsonPath('status', 'processed');
        $this->postJson("/api/platform/events/{$event->id}/retry", self::REASON)->assertStatus(422);
        $this->assertSame([EventStatus::Processed, 'starter', 1], [$event->refresh()->status, $this->planCode($this->restaurant), BillingInvoice::count()]);
    }

    public function test_backfill_previews_then_adds_accounts_usage_and_transitional_plans(): void
    {
        $this->actAs($this->owner);
        $this->posOrder($this->restaurant, $this->item($this->restaurant), 'before-billing-00001')->assertCreated();
        foreach (['usage_periods', 'trial_claims'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('restaurant_billing_accounts')->update(['current_subscription_id' => null]);
        DB::table('subscriptions')->delete();
        DB::table('restaurant_billing_accounts')->delete();
        $this->assertSame(AccessState::Unmanaged, $this->state($this->restaurant));
        $this->posOrder($this->restaurant, $this->item($this->restaurant, 'Rice'), 'before-billing-00002')->assertCreated();

        $options = ['--plan' => 'growth', '--until' => now()->addMonths(3)->toDateString()];
        $this->artisan('billing:backfill', $options)->assertSuccessful();
        $this->assertDatabaseCount('restaurant_billing_accounts', 0);
        $this->artisan('billing:backfill', ['--plan' => 'growth'])->assertFailed();
        $this->artisan('billing:backfill', $options + ['--apply' => true])->assertSuccessful();
        $this->artisan('billing:backfill', $options + ['--apply' => true])->assertSuccessful();

        $this->assertSame([AccessState::Active, 'growth', 2], [$this->state($this->restaurant), $this->planCode($this->restaurant), $this->usage($this->restaurant)]);
        $this->assertFalse(app(EntitlementService::class)->for($this->restaurant->id)->enforced);
        $this->assertDatabaseCount('subscriptions', 1);
        $this->artisan('billing:enforce', ['restaurant' => $this->restaurant->id])->assertSuccessful();
        $this->assertTrue(app(EntitlementService::class)->for($this->restaurant->id)->enforced);
        $this->artisan('billing:enforce', ['restaurant' => $this->restaurant->id, '--off' => true])->assertSuccessful();
        $this->assertFalse(app(EntitlementService::class)->for($this->restaurant->id)->enforced);
    }

    private function signIn(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('auth_token')->plainTextToken);
    }

    /** Signs in as a colleague who has just passed the authenticator check. */
    private function staffMember(PlatformRole $role, string $email = 'staff@example.test'): User
    {
        $user = $this->user($email);
        PlatformStaff::create(['user_id' => $user->id, 'role' => $role, 'totp_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'totp_confirmed_at' => now()->subDay()]);
        $this->signIn($user);
        DB::table('platform_verifications')->insert(['token_id' => $user->tokens()->value('id'), 'user_id' => $user->id, 'verified_at' => now()]);

        return $user;
    }
}
