<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\Enforcement;
use App\Billing\Subscriptions\SubscriptionBook;
use App\Enums\Role;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\Plan;
use App\Models\Billing\Subscription;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Restaurant;
use App\Models\User;
use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantProvisioner;
use Database\Seeders\CurrencyTableSeeder;
use Database\Seeders\MenuTableSeeder;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RolePermissionTableSeeder;
use Database\Seeders\RoleTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class BillingTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.client_api_key' => 'test-client', 'billing.new_restaurant_enforcement' => Enforcement::Enforce->value]);
        $this->withHeader('x-api-key', 'test-client');
        // Keeps generated QR images out of the project.
        $storage = sys_get_temp_dir().'/swiftdinner-tests-'.getmypid();
        @mkdir($storage.'/app/public/qr_codes', 0777, true);
        @mkdir($storage.'/framework/cache/laravel-excel', 0777, true);
        touch($storage.'/installed');
        $this->app->useStoragePath($storage);
        $this->seed([CurrencyTableSeeder::class, MenuTableSeeder::class, PermissionTableSeeder::class, RoleTableSeeder::class, RolePermissionTableSeeder::class]);
    }

    protected function user(string $email, bool $verified = true): User
    {
        $user = new User(['name' => Str::before($email, '@'), 'email' => $email, 'username' => Str::random(12), 'password' => Hash::make('example-password'), 'status' => 5, 'is_guest' => 10]);
        $user->workspace_registered = true;
        $user->restaurant_email_verified_at = $verified ? now() : null;
        $user->save();

        return $user;
    }

    protected function restaurant(User $owner, string $slug): Restaurant
    {
        return app(RestaurantProvisioner::class)->create($owner, [
            'name' => Str::headline($slug), 'slug' => $slug, 'timezone' => 'UTC', 'currency_id' => Currency::where('code', 'USD')->value('id'),
        ], ['name' => 'Main', 'address' => '1 Test Street', 'city' => 'Lagos']);
    }

    /** Gives the restaurant a plan until a date, without a payment. */
    protected function onPlan(Restaurant $restaurant, string $code, $until = null): Subscription
    {
        $book = app(SubscriptionBook::class);

        return $book->write($restaurant->id, fn (BillingAccount $account) => $book->assign($account,
            Plan::where('code', $code)->firstOrFail()->currentVersion(), $until ?? now()->addMonth()));
    }

    /** Turns the restaurant into one that existed before billing: no account, no trial, no usage. */
    protected function withoutBilling(Restaurant $restaurant): void
    {
        \DB::table('restaurant_billing_accounts')->where('restaurant_id', $restaurant->id)->delete();
        foreach (['trial_claims', 'subscriptions', 'usage_periods'] as $table) {
            \DB::table($table)->where('restaurant_id', $restaurant->id)->delete();
        }
    }

    protected function account(Restaurant $restaurant): BillingAccount
    {
        return BillingAccount::with('currentSubscription.planVersion.plan')->where('restaurant_id', $restaurant->id)->firstOrFail();
    }

    protected function branch(Restaurant $restaurant): Branch
    {
        return Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $restaurant->id)->oldest('id')->firstOrFail();
    }

    protected function within(Restaurant $restaurant, callable $work): mixed
    {
        $context = app(RestaurantContext::class);
        $context->restaurant = $restaurant;
        try {
            return $work();
        } finally {
            $context->restaurant = null;
        }
    }

    protected function item(Restaurant $restaurant, string $name = 'Soup'): Item
    {
        return $this->within($restaurant, function () use ($name) {
            $category = ItemCategory::firstOrCreate(['name' => 'Meals', 'slug' => 'meals'], ['status' => 5]);

            return Item::create(['name' => $name, 'slug' => Str::slug($name), 'item_category_id' => $category->id, 'price' => 25, 'status' => 5, 'item_type' => 5, 'is_featured' => 10]);
        });
    }

    protected function table(Restaurant $restaurant, string $name = 'Table 1', int $status = 5, ?int $branchId = null): DiningTable
    {
        return $this->within($restaurant, fn () => DiningTable::create([
            'name' => $name, 'slug' => Str::slug($restaurant->slug.'-'.$name), 'size' => 2, 'status' => $status,
            'branch_id' => $branchId ?? $this->branch($restaurant)->id,
        ]));
    }

    /** Adds a staff member directly, without going through a limit. */
    protected function staff(Restaurant $restaurant, User $user, int $role = Role::WAITER): void
    {
        $restaurant->memberships()->create(['user_id' => $user->id, 'role_id' => $role])->branches()->sync([$this->branch($restaurant)->id]);
    }

    protected function qrOrder(Restaurant $restaurant, DiningTable $table, Item $item, string $key, int $quantity = 1): TestResponse
    {
        return $this->postJson('/api/table/dining-order', [
            'dining_table_id' => $table->id, 'customer_id' => $restaurant->guest_user_id, 'branch_id' => $table->branch_id,
            'subtotal' => 1, 'total' => 1, 'order_type' => 20, 'is_advance_order' => 10, 'source' => 5,
            'items' => json_encode([['item_id' => $item->id, 'quantity' => $quantity]]),
        ], ['X-Dining-Table' => $table->slug, 'Idempotency-Key' => $key]);
    }

    protected function posOrder(Restaurant $restaurant, Item $item, string $key, int $quantity = 1): TestResponse
    {
        return $this->postJson('/api/admin/pos', [
            'customer_id' => $restaurant->guest_user_id, 'branch_id' => $this->branch($restaurant)->id,
            'subtotal' => 25, 'total' => 25, 'order_type' => 15, 'is_advance_order' => 10, 'source' => 15,
            'token' => 7, 'pos_payment_method' => 1, 'pos_received_amount' => 500,
            'items' => json_encode([['item_id' => $item->id, 'quantity' => $quantity]]),
        ], ['X-Restaurant-Id' => $restaurant->id, 'Idempotency-Key' => $key]);
    }

    protected function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
    }

    protected function usage(Restaurant $restaurant): int
    {
        return (int) \DB::table('usage_periods')->where('restaurant_id', $restaurant->id)->value('used');
    }
}
