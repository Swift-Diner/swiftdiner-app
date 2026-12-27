<?php

namespace Tests\Feature\Billing;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\Enforcement;
use App\Billing\Enums\Feature;
use App\Billing\Notices\BillingNotice;
use App\Enums\Role;
use App\Models\Billing\EntitlementOverride;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantInvitation;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;

class EntitlementTest extends BillingTestCase
{
    private User $owner;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user('owner@example.test');
        $this->restaurant = $this->restaurant($this->owner, 'kitchen');
        $this->actAs($this->owner);
    }

    public function test_branch_limit_covers_creation_reactivation_and_their_tables(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $details = ['name' => 'Second', 'city' => 'Lagos', 'state' => 'Lagos', 'zip_code' => '100', 'address' => 'Road', 'status' => 5];

        $this->postJson('/api/admin/setting/branch', $details, $headers)->assertForbidden()
            ->assertJson(['code' => 'limit_reached', 'key' => 'branches', 'allowed' => 1, 'used' => 1, 'requested' => 1, 'action' => 'upgrade']);
        $this->postJson('/api/admin/setting/branch', ['status' => 10] + $details, $headers)->assertCreated();
        $second = Branch::withoutGlobalScopes()->where('name', 'Second')->firstOrFail();
        $this->putJson('/api/admin/setting/branch/'.$second->id, $details, $headers)->assertForbidden()->assertJsonPath('key', 'branches');
        $this->assertSame(10, $second->fresh()?->status ?? Branch::withoutGlobalScopes()->find($second->id)->status);

        // Two branches fit, but the second branch's tables do not.
        $this->override('limit', 'branches', 2);
        $this->override('limit', 'dining_tables', 1);
        $this->table($this->restaurant, 'A');
        $this->table($this->restaurant, 'B', branchId: $second->id);
        $this->putJson('/api/admin/setting/branch/'.$second->id, $details, $headers)->assertForbidden()->assertJsonPath('key', 'dining_tables');
        $this->override('limit', 'dining_tables', 2);
        $this->putJson('/api/admin/setting/branch/'.$second->id, $details, $headers)->assertOk();
    }

    public function test_table_limit_covers_activation_and_keeps_the_existing_qr_code(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'dining_tables', 1);
        $this->table($this->restaurant, 'Active');
        $idle = $this->table($this->restaurant, 'Idle', status: 10);
        DB::table('dining_tables')->where('id', $idle->id)->update(['qr_code' => 'storage/qr_codes/kept.png']);
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $body = ['name' => 'Idle', 'size' => 2, 'status' => 5, 'branch_id' => $idle->branch_id];

        $this->postJson('/api/admin/dining-table/'.$idle->id, $body, $headers)->assertForbidden()->assertJsonPath('key', 'dining_tables');
        $this->assertDatabaseHas('dining_tables', ['id' => $idle->id, 'status' => 10, 'qr_code' => 'storage/qr_codes/kept.png']);
        $this->postJson('/api/admin/dining-table', ['name' => 'New'] + $body, $headers)->assertForbidden();
        $this->assertSame(2, DiningTable::withoutGlobalScopes()->count());
    }

    public function test_an_import_over_the_limit_saves_nothing(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'menu_items', 2);
        $this->item($this->restaurant, 'Soup');
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $file = fn (array $rows) => UploadedFile::fake()->createWithContent('items.xlsx', Excel::raw(new class($rows) implements FromArray
        {
            public function __construct(private array $rows) {}

            public function array(): array
            {
                return [['name', 'category', 'tax', 'item_type', 'price', 'featured', 'description', 'caution', 'status'], ...$this->rows];
            }
        }, Format::XLSX));
        $row = fn (string $name, string $status = 'active') => [$name, 'Meals', '', 'veg', 10, 'no', '', '', $status];

        $this->postJson('/api/admin/item/import/file', ['file' => $file([$row('One'), $row('Two')])], $headers)
            ->assertForbidden()->assertJson(['key' => 'menu_items', 'used' => 1, 'requested' => 2, 'allowed' => 2]);
        $this->assertSame(1, Item::withoutGlobalScopes()->count());
        // Inactive rows use no allowance.
        $this->postJson('/api/admin/item/import/file', ['file' => $file([$row('One'), $row('Two', 'inactive')])], $headers)->assertStatus(202);
        $this->assertSame(3, Item::withoutGlobalScopes()->count());
    }

    public function test_seats_count_people_and_open_invitations_once(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'staff_seats', 3);
        $branch = $this->branch($this->restaurant)->id;
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $invite = fn (string $email) => $this->postJson("/api/restaurants/{$this->restaurant->id}/invitations", ['email' => $email, 'role_id' => Role::WAITER, 'branch_ids' => [$branch]]);
        $person = fn (string $email) => ['name' => 'Person', 'email' => $email, 'password' => 'example-password', 'password_confirmation' => 'example-password', 'status' => 5, 'country_code' => '', 'phone' => '', 'branch_id' => $branch];

        $guest = $this->user('guest@example.test');
        $invite('guest@example.test')->assertCreated();
        $invite('guest@example.test')->assertCreated();
        $this->assertSame(2, $this->seats());
        $this->postJson('/api/admin/waiter', $person('waiter@example.test'), $headers)->assertCreated();
        $this->assertSame(3, $this->seats());

        // Both ways of adding staff stop at the limit. Customers are unaffected.
        $invite('late@example.test')->assertForbidden()->assertJsonPath('key', 'staff_seats');
        $this->postJson('/api/admin/waiter', $person('late@example.test'), $headers)->assertForbidden()->assertJsonPath('key', 'staff_seats');
        $this->assertDatabaseMissing('users', ['email' => 'late@example.test']);
        $this->postJson('/api/admin/customer', $person('diner@example.test'), $headers)->assertCreated();
        $this->assertSame(3, $this->seats());

        // Acceptance uses the reserved seat, so it works at the limit and adds nothing.
        $invitation = RestaurantInvitation::where('email', 'guest@example.test')->firstOrFail();
        $this->actAs($guest);
        $url = URL::temporarySignedRoute('restaurants.invitation.accept', $invitation->expires_at, ['invitation' => $invitation->id]);
        $this->postJson($url)->assertOk();
        $this->assertSame(3, $this->seats());

        // An expired invitation frees its seat, and renewing it needs one again.
        $this->actAs($this->owner);
        $this->override('limit', 'staff_seats', 4);
        $invite('fourth@example.test')->assertCreated();
        RestaurantInvitation::where('email', 'fourth@example.test')->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(3, $this->seats());
        $invite('fifth@example.test')->assertCreated();
        $invite('fourth@example.test')->assertForbidden();
    }

    public function test_starter_blocks_premium_screens_after_the_role_check(): void
    {
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        foreach (['kds-order', 'oss-order', 'sales-report', 'items-report', 'sales-report/export'] as $path) {
            $this->getJson('/api/admin/'.$path, $headers)->assertSuccessful();
        }
        $this->onPlan($this->restaurant, 'starter');
        foreach (['kds-order' => 'kitchen_display', 'oss-order' => 'order_status_screen', 'sales-report' => 'detailed_reports', 'items-report/pdf' => 'detailed_reports'] as $path => $key) {
            $this->getJson('/api/admin/'.$path, $headers)->assertForbidden()->assertJson(['code' => 'feature_unavailable', 'key' => $key]);
        }
        $this->posOrder($this->restaurant, $this->item($this->restaurant), 'pos-key-00000000001')->assertForbidden()->assertJsonPath('key', 'pos');
        $this->getJson('/api/admin/table-order', $headers)->assertOk();
        $this->getJson('/api/admin/dashboard/total-orders', $headers)->assertOk();

        // A waiter has no permission for these screens and is told only that.
        $waiter = $this->user('waiter@example.test');
        $this->staff($this->restaurant, $waiter);
        $this->actAs($waiter);
        $this->getJson('/api/admin/sales-report', $headers)->assertForbidden()->assertJsonMissingPath('code');
    }

    public function test_consolidated_reports_need_pro_and_access_to_every_branch(): void
    {
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $second = $this->within($this->restaurant, fn () => Branch::create(['name' => 'Second', 'city' => 'x', 'state' => 'x', 'zip_code' => '1', 'address' => 'x', 'status' => 5]));
        $item = $this->item($this->restaurant);
        $this->qrOrder($this->restaurant, $this->table($this->restaurant, 'A'), $item, 'branch-one-key-0001')->assertCreated();
        $this->qrOrder($this->restaurant, $this->table($this->restaurant, 'B', branchId: $second->id), $item, 'branch-two-key-0001')->assertCreated();

        $this->getJson('/api/admin/sales-report?all_branches=1', $headers)->assertForbidden()->assertJsonPath('key', 'consolidated_reports');
        $this->getJson('/api/admin/sales-report', $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->onPlan($this->restaurant, 'pro');
        $this->getJson('/api/admin/sales-report?all_branches=1', $headers)->assertOk()->assertJsonCount(2, 'data');

        $manager = $this->user('manager@example.test');
        $this->staff($this->restaurant, $manager, Role::BRANCH_MANAGER);
        $this->actAs($manager);
        $this->getJson('/api/admin/sales-report?all_branches=1', $headers)->assertForbidden()->assertJsonMissingPath('code');
        $this->getJson('/api/admin/sales-report', $headers)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_an_order_is_created_and_counted_once_per_submission(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'monthly_orders', 1);
        $table = $this->table($this->restaurant);
        $item = $this->item($this->restaurant);

        $first = $this->qrOrder($this->restaurant, $table, $item, 'retry-key-0000000001')->assertCreated();
        // The retry returns the order that used the last unit, with its receipt.
        $retry = $this->qrOrder($this->restaurant, $table, $item, 'retry-key-0000000001')->assertOk();
        $this->assertSame($first->json('data.id'), $retry->json('data.id'));
        $this->assertSame($first->json('receipt_token'), $retry->json('receipt_token'));
        $this->assertSame(1, $this->usage($this->restaurant));

        $this->qrOrder($this->restaurant, $table, $item, 'retry-key-0000000001', 2)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->qrOrder($this->restaurant, $table, $item, '')->assertStatus(422)->assertJsonPath('code', 'idempotency_key_required');
        // Another table cannot use the key to read this order.
        $other = $this->qrOrder($this->restaurant, $this->table($this->restaurant, 'Other'), $item, 'retry-key-0000000001')->assertForbidden();
        $this->assertSame(['status', 'message', 'code'], array_keys($other->json()));
        $this->assertSame('ordering_unavailable', $other->json('code'));
        $this->assertStringNotContainsStringIgnoringCase('plan', $other->json('message'));
        $this->assertSame(1, Order::withoutGlobalScopes()->count());
    }

    public function test_failed_orders_are_free_cancelled_orders_count_and_the_month_resets_in_utc(): void
    {
        config(['app.timezone' => 'Asia/Dhaka']);
        date_default_timezone_set('Asia/Dhaka');
        $this->travelTo('2027-01-31 23:30:00 UTC');
        $this->onPlan($this->restaurant, 'growth', now()->addYear());
        $this->override('limit', 'monthly_orders', 1, 365);
        $item = $this->item($this->restaurant);

        $this->posOrder($this->restaurant, $item, 'bad-order-key-000001', 0)->assertStatus(422);
        $this->assertSame(0, $this->usage($this->restaurant));
        $id = $this->posOrder($this->restaurant, $item, 'good-order-key-00001')->assertCreated()->json('data.id');
        DB::table('orders')->where('id', $id)->update(['status' => 16]);
        $this->posOrder($this->restaurant, $item, 'over-order-key-00001')->assertForbidden()
            ->assertJson(['code' => 'limit_reached', 'key' => 'monthly_orders', 'allowed' => 1, 'used' => 1, 'resets_at' => '2027-02-01T00:00:00+00:00']);

        $this->travelTo('2027-02-01 00:00:05 UTC');
        $this->posOrder($this->restaurant, $item, 'over-order-key-00001')->assertCreated();
        date_default_timezone_set('UTC');
    }

    public function test_access_follows_the_recorded_dates_and_keeps_fulfilment_open(): void
    {
        $table = $this->table($this->restaurant);
        $item = $this->item($this->restaurant);
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $order = $this->qrOrder($this->restaurant, $table, $item, 'before-expiry-000001')->assertCreated();
        $this->getJson('/api/frontend/setting', ['X-Dining-Table' => $table->slug])->assertJsonPath('data.ordering_available', true);

        $this->travel(14)->days();
        $this->travel(1)->minutes();
        $this->assertSame(AccessState::Expired, app(EntitlementService::class)->for($this->restaurant->id)->state);
        $this->qrOrder($this->restaurant, $table, $item, 'after-expiry-0000001')->assertForbidden()->assertJsonPath('code', 'ordering_unavailable');
        $this->postJson('/api/admin/dining-table', ['name' => 'New', 'size' => 2, 'status' => 5, 'branch_id' => $table->branch_id], $headers)
            ->assertForbidden()->assertJson(['code' => 'subscription_required', 'action' => 'choose_plan']);
        $this->getJson('/api/frontend/setting', ['X-Dining-Table' => $table->slug])->assertOk()->assertJsonPath('data.ordering_available', false);

        $id = $order->json('data.id');
        $this->getJson('/api/table/dining-order/show/'.$id, ['X-Dining-Table' => $table->slug, 'X-Receipt-Token' => $order->json('receipt_token')])->assertOk();
        $this->postJson('/api/admin/table-order/change-status/'.$id, ['status' => 4], $headers)->assertSuccessful();
        $this->postJson('/api/admin/table-order/change-payment-status/'.$id, ['payment_status' => 5], $headers)->assertSuccessful();
        $this->get('/api/admin/table-order/export', $headers)->assertSuccessful();
        // Reducing use is always possible.
        $this->postJson('/api/admin/dining-table/'.$table->id, ['name' => 'Table 1', 'size' => 2, 'status' => 10, 'branch_id' => $table->branch_id], $headers)->assertOk();
    }

    public function test_expired_overrides_keep_records_and_block_only_growth(): void
    {
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'menu_items', 101);
        $this->override('feature', 'pos', 1);
        $category = $this->item($this->restaurant)->item_category_id;
        $this->within($this->restaurant, fn () => collect(range(2, 101))->each(fn ($i) => Item::create([
            'name' => "Item {$i}", 'slug' => "item-{$i}", 'item_category_id' => $category, 'price' => 1, 'status' => 5, 'item_type' => 5, 'is_featured' => 10,
        ])));
        $service = app(EntitlementService::class);
        $this->assertTrue($service->for($this->restaurant->id)->allows(Feature::Pos));

        $this->travel(8)->days();
        $this->assertFalse($service->for($this->restaurant->id)->allows(Feature::Pos));
        $this->assertSame(101, Item::withoutGlobalScopes()->where('status', 5)->count());
        $headers = ['X-Restaurant-Id' => $this->restaurant->id];
        $body = ['item_category_id' => $category, 'price' => 2, 'status' => 5, 'item_type' => 5, 'is_featured' => 10, 'order' => 1];
        $existing = Item::withoutGlobalScopes()->where('name', 'Item 2')->firstOrFail();
        $this->postJson('/api/admin/item', ['name' => 'One more'] + $body, $headers)->assertForbidden()->assertJsonPath('used', 101);
        $this->postJson('/api/admin/item/'.$existing->id, ['name' => 'Item 2 renamed'] + $body, $headers)->assertOk();
    }

    public function test_report_only_allows_everything_and_still_counts(): void
    {
        $this->account($this->restaurant)->update(['enforcement' => Enforcement::Report]);
        $this->onPlan($this->restaurant, 'starter');
        $this->override('limit', 'monthly_orders', 0);
        $item = $this->item($this->restaurant);
        $this->posOrder($this->restaurant, $item, 'report-only-key-0001')->assertCreated();
        $this->assertSame(1, $this->usage($this->restaurant));

        // Suspension is separate from billing and applies in either mode.
        DB::table('restaurant_suspensions')->insert(['restaurant_id' => $this->restaurant->id, 'reason' => 'Private reason', 'support_contact' => 'help@example.test', 'suspended_at' => now()]);
        $this->posOrder($this->restaurant, $item, 'report-only-key-0002')->assertForbidden()
            ->assertJson(['code' => 'restaurant_suspended', 'contact' => 'help@example.test'])->assertDontSee('Private reason');
        $this->assertSame(AccessState::Active, app(EntitlementService::class)->for($this->restaurant->id)->state);
    }

    public function test_the_owner_hears_about_each_threshold_once(): void
    {
        Notification::fake();
        $this->onPlan($this->restaurant, 'growth');
        $this->override('limit', 'monthly_orders', 5);
        $item = $this->item($this->restaurant);
        foreach (range(1, 5) as $i) {
            $this->posOrder($this->restaurant, $item, 'threshold-key-000000'.$i)->assertCreated();
        }
        Notification::assertSentOnDemandTimes(BillingNotice::class, 2);
        $this->assertDatabaseHas('billing_reminders', ['event' => 'order_usage_80', 'period_key' => now('UTC')->format('Y-m')]);
        $this->assertDatabaseHas('billing_reminders', ['event' => 'order_usage_100']);
    }

    private function override(string $kind, string $key, int $value, int $days = 7): void
    {
        EntitlementOverride::create(['restaurant_id' => $this->restaurant->id, 'kind' => $kind, 'key' => $key, 'value' => $value,
            'starts_at' => now(), 'expires_at' => now()->addDays($days), 'reason' => 'Test']);
    }

    private function seats(): int
    {
        return app(\App\Billing\Entitlements\CapacityCounter::class)->count($this->restaurant->id, \App\Billing\Enums\Limit::StaffSeats);
    }
}
