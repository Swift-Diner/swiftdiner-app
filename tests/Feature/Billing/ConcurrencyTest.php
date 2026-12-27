<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\Limit;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Subscription;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use App\Platform\PlatformActor;
use App\Platform\SubscriptionAdministration;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Races separate processes against a real database, because SQLite in memory cannot show whether row
 * locks work. It is skipped in the normal suite. To run it, point it at an EMPTY MySQL database whose
 * name contains "test"; its tables are dropped first:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=swiftdinner_test php artisan test tests/Feature/Billing/ConcurrencyTest.php
 */
class ConcurrencyTest extends PaystackTestCase
{
    private const PROCESSES = 6;

    /** Other processes must see the prepared data, so it is committed. */
    protected $connectionsToTransact = [];

    private User $owner;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || !str_contains((string) getenv('DB_DATABASE'), 'test') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs a MySQL test database and the pcntl extension.');
        }
        RefreshDatabaseState::$migrated = false;
        parent::setUp();
        config(['cache.stores.file.path' => storage_path('framework/cache/race'), 'cache.stores.file.lock_path' => storage_path('framework/cache/race'), 'cache.default' => 'file']);
        $this->owner = $this->user('owner@example.test');
        $this->restaurant = $this->restaurant($this->owner, 'kitchen');
        $this->onPlan($this->restaurant, 'growth');
    }

    public function test_the_last_order_of_the_month_is_taken_once(): void
    {
        $item = $this->item($this->restaurant);
        $table = $this->table($this->restaurant);
        $this->fillMonthTo(1);
        $results = $this->race(fn (int $i) => $i % 2
            ? $this->posOrder($this->restaurant, $item, 'race-pos-order-000'.$i)
            : $this->qrOrder($this->restaurant, $table, $item, 'race-qr-order-0000'.$i));

        $this->assertSame([201 => 1, 403 => self::PROCESSES - 1], $this->tally($results));
        $this->assertSame([5000, 1], [$this->usage($this->restaurant), Order::withoutGlobalScopes()->count()]);
    }

    public function test_one_retried_order_is_saved_once_even_with_the_last_unit(): void
    {
        $item = $this->item($this->restaurant);
        $this->fillMonthTo(1);
        $results = $this->race(fn () => $this->posOrder($this->restaurant, $item, 'race-same-order-0001'));

        $this->assertSame([200 => self::PROCESSES - 1, 201 => 1], $this->tally($results));
        $this->assertCount(1, array_unique(array_column($results, 'id')));
        $this->assertSame([5000, 1], [$this->usage($this->restaurant), Order::withoutGlobalScopes()->count()]);
    }

    public function test_the_last_table_is_added_once(): void
    {
        $this->app->make(PlatformActor::class)->label = 'test';
        $this->app->make(SubscriptionAdministration::class)->grantOverride($this->restaurant, 'limit', Limit::DiningTables->value, 1, now()->addDay(), 'Race');
        $branch = $this->branch($this->restaurant)->id;
        $results = $this->race(fn (int $i) => $this->postJson('/api/admin/dining-table',
            ['name' => 'Table '.$i, 'size' => 2, 'status' => 5, 'branch_id' => $branch], ['X-Restaurant-Id' => $this->restaurant->id]));

        $this->assertSame([201 => 1, 403 => self::PROCESSES - 1], $this->tally($results));
        $this->assertSame(1, DB::table('dining_tables')->count());
    }

    public function test_only_one_of_several_new_restaurants_gets_the_trial(): void
    {
        $newOwner = $this->user('new@example.test');
        $results = $this->race(function (int $i) use ($newOwner) {
            $this->restaurant($newOwner, 'new-'.$i);

            return null;
        });

        $this->assertSame([200 => self::PROCESSES], $this->tally($results));
        $created = Restaurant::where('owner_id', $newOwner->id)->pluck('id');
        $this->assertCount(self::PROCESSES, $created);
        $this->assertSame(1, Subscription::whereIn('restaurant_id', $created)->count());
        $this->assertSame(1, DB::table('trial_claims')->where('user_id', $newOwner->id)->count());
    }

    public function test_a_trial_started_at_several_restaurants_at_once_is_given_once(): void
    {
        $newOwner = $this->user('new@example.test');
        $restaurants = array_map(fn (int $i) => $this->restaurant($newOwner, 'new-'.$i), range(0, 2));
        array_walk($restaurants, fn (Restaurant $restaurant) => $this->withoutBilling($restaurant));
        $this->owner = $newOwner;
        $results = $this->race(fn (int $i) => $this->postJson($this->billing($restaurants[$i % 3], '/trial')));

        $this->assertSame([201 => 1, 409 => self::PROCESSES - 1], $this->tally($results));
        $this->assertSame(1, Subscription::whereIn('restaurant_id', array_column($restaurants, 'id'))->count());
        $this->assertSame(1, DB::table('trial_claims')->where('user_id', $newOwner->id)->count());
    }

    public function test_a_payment_confirmed_from_every_side_at_once_is_applied_once(): void
    {
        $this->actAs($this->owner);
        $reference = $this->startCheckout($this->restaurant, $this->price('pro'));
        $this->paystack->pay($reference);
        $before = Subscription::count();
        $results = $this->race(fn (int $i) => $i % 2
            ? $this->charged($reference) : $this->getJson($this->billing($this->restaurant, '/checkout/'.$reference)));

        $this->assertSame([200 => self::PROCESSES], $this->tally($results));
        $this->assertSame([1, $before + 1, 'pro'], [BillingInvoice::count(), Subscription::count(), $this->planCode($this->restaurant)]);
    }

    /** Leaves room for this many orders under the Growth limit of 5,000. */
    private function fillMonthTo(int $left): void
    {
        DB::table('usage_periods')->insert([
            'restaurant_id' => $this->restaurant->id, 'metric' => 'monthly_orders', 'period_start' => now('UTC')->startOfMonth()->toDateString(),
            'used' => 5000 - $left, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Runs the work in separate processes that all start at the same moment.
     *
     * @return list<array{status: int, id: mixed, body: mixed}>
     */
    private function race(Closure $work): array
    {
        $this->actAs($this->owner);
        $start = microtime(true) + 0.4;
        $directory = storage_path('framework');
        $children = [];
        DB::purge();
        for ($i = 0; $i < self::PROCESSES; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::reconnect();
                    DB::select('select 1');
                    @time_sleep_until($start);
                    $response = $work($i);
                    $body = json_decode((string) $response?->getContent(), true);
                    $result = ['status' => $response?->status() ?? 200, 'id' => $body['data']['id'] ?? null, 'body' => $body];
                } catch (Throwable $exception) {
                    $result = ['status' => 0, 'id' => null, 'body' => $exception::class.': '.$exception->getMessage()];
                }
                file_put_contents("{$directory}/race-{$i}.json", json_encode($result));
                // Ends the copy at once, so it does not run the test runner's own shutdown.
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        array_walk($children, fn (int $pid) => pcntl_waitpid($pid, $status));
        DB::reconnect();

        return array_map(function (int $i) use ($directory) {
            $file = "{$directory}/race-{$i}.json";
            $result = json_decode((string) @file_get_contents($file), true) ?? ['status' => -1, 'id' => null, 'body' => 'No result'];
            @unlink($file);

            return $result;
        }, range(0, self::PROCESSES - 1));
    }

    private function tally(array $results): array
    {
        $tally = array_count_values(array_column($results, 'status'));
        ksort($tally);
        if (isset($tally[0]) || isset($tally[-1]) || isset($tally[500])) {
            $this->fail(json_encode($results, JSON_PRETTY_PRINT));
        }

        return $tally;
    }
}
