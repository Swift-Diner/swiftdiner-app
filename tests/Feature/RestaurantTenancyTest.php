<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Events\SendResetPassword;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Restaurant;
use App\Models\User;
use App\Tenancy\RestaurantContext;
use Database\Seeders\CurrencyTableSeeder;
use Database\Seeders\MenuTableSeeder;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\RolePermissionTableSeeder;
use Database\Seeders\RoleTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantTenancyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.client_api_key' => 'test-client']);
        $this->withHeader('x-api-key', 'test-client');
        $this->seed([CurrencyTableSeeder::class, MenuTableSeeder::class, PermissionTableSeeder::class, RoleTableSeeder::class, RolePermissionTableSeeder::class]);
    }

    public function test_shared_login_registers_and_verifies_a_user_before_provisioning(): void
    {
        $this->postJson('/api/auth/signup/workspace', [
            'name' => 'New Owner', 'email' => 'owner@example.test', 'password' => 'example-password',
            'password_confirmation' => 'example-password',
        ])->assertCreated();

        $login = $this->postJson('/api/auth/login', ['email' => 'owner@example.test', 'password' => 'example-password'])
            ->assertCreated()->assertJsonPath('restaurants', [])->assertJsonPath('legacy_dashboard', false);
        $token = $login->json('token');
        $this->withToken($token)->postJson('/api/restaurants', $this->details('first-kitchen'))->assertForbidden();
        $this->getJson('/api/auth/email/verification')->assertOk()
            ->assertJsonPath('email', 'owner@example.test')->assertJsonPath('verified', false);
        $this->postJson('/api/auth/email/verification')->assertOk()->assertJsonPath('verified', false);

        $user = User::where('email', 'owner@example.test')->firstOrFail();
        $parameters = ['user' => $user, 'email' => sha1($user->email)];
        $expiredUrl = URL::temporarySignedRoute('workspace.email.verify', now()->subMinute(), $parameters);
        $this->get($expiredUrl)->assertRedirect('/onboarding/verify-email?link=invalid');
        $this->assertNull($user->fresh()->restaurant_email_verified_at);

        $url = URL::temporarySignedRoute('workspace.email.verify', now()->addMinutes(3), $parameters);
        $this->get($url)->assertRedirect('/onboarding/verify-email?verified=1');
        $this->assertNotNull($user->fresh()->restaurant_email_verified_at);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/email/verification')->assertOk()->assertJsonPath('verified', true);
        $restaurant = $this->createRestaurant('first-kitchen');
        $second = $this->createRestaurant('second-kitchen');
        $this->getJson('/api/restaurants')->assertOk()->assertJsonCount(2, 'restaurants');
        $this->assertSame($user->id, (int) $restaurant->owner_id);
        $this->assertSame($user->id, (int) $second->owner_id);
        $this->postJson('/api/restaurants/'.$restaurant->id.'/context')->assertOk()->assertJsonPath('is_owner', true);
    }

    public function test_dashboard_queries_and_record_binding_follow_the_selected_restaurant(): void
    {
        $owner = $this->user('multiple@example.test');
        Sanctum::actingAs($owner);
        $first = $this->createRestaurant('north-kitchen');
        $second = $this->createRestaurant('south-kitchen');
        $firstBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $first->id)->firstOrFail();
        $secondBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $second->id)->firstOrFail();

        $this->getJson('/api/admin/setting/branch')->assertForbidden();
        $this->getJson('/api/admin/setting/branch', ['X-Restaurant-Id' => $first->id])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $firstBranch->id);
        $this->getJson('/api/admin/setting/branch/show/'.$secondBranch->id, ['X-Restaurant-Id' => $first->id])->assertNotFound();
        $this->getJson('/api/frontend/setting', ['X-Restaurant-Id' => $second->id])->assertOk()
            ->assertJsonPath('data.company_name', 'south-kitchen');

        $this->postJson('/api/admin/setting/item-category', ['name' => 'Dinner', 'status' => 5], ['X-Restaurant-Id' => $first->id])->assertSuccessful();
        $this->postJson('/api/admin/setting/item-category', ['name' => 'Dinner', 'status' => 5], ['X-Restaurant-Id' => $second->id])->assertSuccessful();
        $this->assertDatabaseHas('item_categories', ['restaurant_id' => $first->id, 'name' => 'Dinner']);
        $this->assertDatabaseHas('item_categories', ['restaurant_id' => $second->id, 'name' => 'Dinner']);
        Sanctum::actingAs($this->user('outsider@example.test'));
        $this->getJson('/api/admin/setting/branch', ['X-Restaurant-Id' => $first->id])->assertForbidden();
    }

    public function test_qr_order_and_receipt_use_the_bound_table_and_restaurant_catalogue(): void
    {
        $owner = $this->user('qr-owner@example.test');
        Sanctum::actingAs($owner);
        $restaurant = $this->createRestaurant('qr-kitchen');
        $branch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $restaurant->id)->firstOrFail();
        $context = app(RestaurantContext::class);
        $context->restaurant = $restaurant;
        $category = ItemCategory::create(['name' => 'Meals', 'slug' => 'meals', 'status' => 5]);
        $item = Item::create(['name' => 'Soup', 'slug' => 'soup', 'item_category_id' => $category->id, 'price' => 25, 'status' => 5, 'item_type' => 5, 'is_featured' => 10]);
        $table = DiningTable::create(['name' => 'Table 1', 'slug' => 'qr-kitchen-table', 'size' => 2, 'status' => 5, 'branch_id' => $branch->id]);
        $context->restaurant = null;

        $order = $this->postJson('/api/table/dining-order', [
            'dining_table_id' => $table->id, 'customer_id' => $owner->id, 'branch_id' => $branch->id,
            'subtotal' => 1, 'total' => 1, 'order_type' => 20, 'is_advance_order' => 10, 'source' => 5,
            'items' => json_encode([['item_id' => $item->id, 'quantity' => 2, 'item_price' => 1]]),
        ], ['X-Dining-Table' => $table->slug, 'Idempotency-Key' => 'qr-order-0000000001'])->assertSuccessful();
        $id = $order->json('data.id');
        $this->assertDatabaseHas('orders', ['id' => $id, 'restaurant_id' => $restaurant->id, 'total' => 50, 'user_id' => $restaurant->guest_user_id]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'restaurant_id' => $restaurant->id]);
        $this->getJson('/api/table/dining-order/show/'.$id, ['X-Dining-Table' => $table->slug])->assertNotFound();
        $this->getJson('/api/table/dining-order/show/'.$id, [
            'X-Dining-Table' => $table->slug, 'X-Receipt-Token' => $order->json('receipt_token'),
        ])->assertOk();

        $pos = $this->postJson('/api/admin/pos', [
            'customer_id' => $restaurant->guest_user_id, 'branch_id' => $branch->id,
            'subtotal' => 25, 'total' => 25, 'order_type' => 15, 'is_advance_order' => 10, 'source' => 15,
            'token' => 7, 'pos_payment_method' => 1, 'pos_received_amount' => 25,
            'items' => json_encode([['item_id' => $item->id, 'quantity' => 1]]),
        ], ['X-Restaurant-Id' => $restaurant->id, 'Idempotency-Key' => 'pos-order-0000000001'])->assertSuccessful();
        $this->getJson('/api/admin/kds-order', ['X-Restaurant-Id' => $restaurant->id])->assertOk();
        $this->postJson('/api/admin/kds-order/change-status/'.$pos->json('data.id'), ['status' => 7],
            ['X-Restaurant-Id' => $restaurant->id])->assertSuccessful();
        $this->getJson('/api/admin/dashboard/total-orders', ['X-Restaurant-Id' => $restaurant->id])->assertOk();
        $this->getJson('/api/admin/sales-report', ['X-Restaurant-Id' => $restaurant->id])->assertOk();
    }

    public function test_invited_member_uses_the_same_account_and_only_gets_assigned_branches(): void
    {
        Sanctum::actingAs($this->user('invite-owner@example.test'));
        $restaurant = $this->createRestaurant('staff-kitchen');
        $branch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $restaurant->id)->firstOrFail();
        $staff = $this->user('staff@example.test');
        $customerMembership = $restaurant->memberships()->create(['user_id' => $staff->id, 'role_id' => Role::CUSTOMER]);
        $invite = $this->postJson('/api/restaurants/'.$restaurant->id.'/invitations', [
            'email' => 'staff@example.test', 'role_id' => Role::CHEF, 'branch_ids' => [$branch->id],
        ])->assertCreated();
        $this->assertSame('/', parse_url($invite->json('url'), PHP_URL_PATH) ?? '/');
        parse_str(parse_url($invite->json('url'), PHP_URL_QUERY), $arguments);
        $this->postJson($arguments['invitation'])->assertForbidden();

        Sanctum::actingAs($staff);
        $this->postJson($arguments['invitation'])->assertOk();
        $this->postJson($arguments['invitation'])->assertOk();
        $member = $restaurant->memberships()->where('user_id', $staff->id)->sole();
        $this->assertSame($customerMembership->id, $member->id);
        $this->assertSame(Role::CHEF, (int) $member->role_id);
        $this->getJson('/api/admin/setting/branch', ['X-Restaurant-Id' => $restaurant->id])
            ->assertOk()->assertJsonPath('data.0.id', $branch->id);
        $this->getJson('/api/admin/setting/company', ['X-Restaurant-Id' => $restaurant->id])->assertForbidden();
        $member->delete();
        $this->getJson('/api/admin/setting/branch', ['X-Restaurant-Id' => $restaurant->id])->assertForbidden();
        $this->postJson($arguments['invitation'])->assertStatus(410);
    }

    public function test_existing_employee_endpoints_create_and_manage_restaurant_memberships(): void
    {
        $owner = $this->user('employee-owner@example.test');
        Sanctum::actingAs($owner);
        $first = $this->createRestaurant('first-roster');
        $second = $this->createRestaurant('second-roster');
        $firstBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $first->id)->sole();
        $secondBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $second->id)->sole();
        $firstContext = ['X-Restaurant-Id' => $first->id];
        $secondContext = ['X-Restaurant-Id' => $second->id];
        $url = '/api/admin/employee';
        $form = [
            'name' => 'Shift operator', 'email' => 'operator@example.test', 'status' => 5,
            'password' => 'employee-password', 'password_confirmation' => 'employee-password',
            'branch_id' => $firstBranch->id, 'role_id' => Role::POS_OPERATOR,
        ];

        $this->postJson($url, array_replace($form, ['branch_id' => $secondBranch->id]), $firstContext)
            ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        $id = $this->postJson($url, $form, $firstContext)->assertCreated()
            ->assertJsonPath('data.role_id', Role::POS_OPERATOR)->assertJsonPath('data.branch_id', $firstBranch->id)
            ->assertJsonPath('data.can_manage_account', true)->json('data.id');
        $this->assertDatabaseHas('users', ['id' => $id, 'created_for_restaurant_id' => $first->id]);
        $this->assertDatabaseHas('restaurant_memberships', ['user_id' => $id, 'restaurant_id' => $first->id, 'role_id' => Role::POS_OPERATOR]);
        $this->getJson($url, $firstContext)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url, $secondContext)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'/show/'.$id, $firstContext)->assertOk()->assertJsonPath('data.role_id', Role::POS_OPERATOR);
        $this->getJson($url.'/show/'.$id, $secondContext)->assertNotFound();
        $this->postJson($url, array_replace($form, ['email' => 'OPERATOR@example.test', 'branch_id' => $secondBranch->id]), $secondContext)
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        unset($form['password'], $form['password_confirmation']);
        $form['name'] = 'Lead operator';
        $this->putJson($url.'/'.$id, $form, $firstContext)->assertOk()->assertJsonPath('data.name', 'Lead operator');

        $shared = $second->memberships()->create(['user_id' => $id, 'role_id' => Role::STUFF]);
        $shared->branches()->attach($secondBranch);
        $this->getJson($url.'/show/'.$id, $secondContext)->assertOk()->assertJsonPath('data.role_id', Role::STUFF)
            ->assertJsonPath('data.can_manage_account', false);
        $this->postJson($url.'/change-password/'.$id, ['password' => 'changed', 'password_confirmation' => 'changed'], $firstContext)
            ->assertForbidden();
        $this->putJson($url.'/'.$id, array_replace($form, ['role_id' => Role::STUFF]), $firstContext)
            ->assertOk()->assertJsonPath('data.role_id', Role::STUFF);
        $this->deleteJson($url.'/'.$id, [], $firstContext)->assertStatus(202);
        $this->getJson($url.'/show/'.$id, $firstContext)->assertNotFound();
        $this->getJson($url.'/show/'.$id, $secondContext)->assertOk();
        $this->postJson('/api/auth/login', ['email' => $form['email'], 'password' => 'employee-password'])
            ->assertCreated()->assertJsonPath('restaurant_id', $second->id);
    }

    public function test_customer_waiter_chef_and_administrator_endpoints_use_restaurant_memberships(): void
    {
        $owner = $this->user('directory-owner@example.test');
        Sanctum::actingAs($owner);
        $first = $this->createRestaurant('directory-first');
        $second = $this->createRestaurant('directory-second');
        $firstBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $first->id)->sole();
        $secondBranch = Branch::withoutGlobalScope('restaurant')->where('restaurant_id', $second->id)->sole();
        $firstContext = ['X-Restaurant-Id' => $first->id];
        $secondContext = ['X-Restaurant-Id' => $second->id];
        $people = [];

        foreach (['customer' => Role::CUSTOMER, 'waiter' => Role::WAITER, 'chef' => Role::CHEF, 'administrator' => Role::ADMIN] as $route => $role) {
            $url = '/api/admin/'.$route;
            $form = [
                'name' => ucfirst($route).' One', 'email' => $route.'-one@example.test', 'status' => 5,
                'password' => 'directory-password', 'password_confirmation' => 'directory-password',
                'branch_id' => $firstBranch->id,
            ];
            if ($role !== Role::CUSTOMER) {
                $this->postJson($url, array_replace($form, ['branch_id' => $secondBranch->id]), $firstContext)
                    ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
            }
            $id = $this->postJson($url, $form, $firstContext)->assertCreated()
                ->assertJsonPath('data.branch_id', $role === Role::CUSTOMER ? 0 : $firstBranch->id)->json('data.id');
            $this->assertDatabaseHas('restaurant_memberships', ['restaurant_id' => $first->id, 'user_id' => $id, 'role_id' => $role]);
            $this->assertFalse(User::findOrFail($id)->hasRole($role));
            $this->getJson($url, $firstContext)->assertOk()->assertJsonFragment(['email' => $form['email']]);
            $this->getJson($url, $secondContext)->assertOk()->assertJsonMissing(['email' => $form['email']]);
            $this->getJson($url.'/show/'.$id, $secondContext)->assertNotFound();
            unset($form['password'], $form['password_confirmation']);
            $form['name'] = 'Updated '.$route;
            $this->putJson($url.'/'.$id, $form, $firstContext)->assertOk()->assertJsonPath('data.name', $form['name']);
            $people[$role] = User::findOrFail($id);
        }

        $customer = $people[Role::CUSTOMER];
        $admin = $people[Role::ADMIN];
        $this->getJson('/api/admin/chef/show/'.$people[Role::WAITER]->id, $firstContext)->assertNotFound();
        $this->getJson('/api/admin/users?role_id='.Role::CUSTOMER, $firstContext)->assertOk()
            ->assertJsonFragment(['id' => $customer->id])->assertJsonMissing(['id' => $admin->id]);
        $this->getJson('/api/admin/administrator/show/'.$admin->id, $firstContext)->assertOk()->assertJsonPath('data.role_id', Role::ADMIN);
        $this->deleteJson('/api/admin/administrator/'.$owner->id, [], $firstContext)->assertForbidden();
        $this->deleteJson('/api/admin/customer/'.$first->guest_user_id, [], $firstContext)->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/waiter', $firstContext)->assertOk();
        $this->getJson('/api/admin/waiter', $secondContext)->assertForbidden();
        $this->deleteJson('/api/admin/administrator/'.$admin->id, [], $firstContext)->assertForbidden();

        $customer->restaurants()->attach($second, ['role_id' => Role::CUSTOMER]);
        Sanctum::actingAs($customer);
        $this->getJson('/api/restaurants')->assertOk()->assertJsonPath('restaurants', []);
        $this->postJson('/api/restaurants/'.$first->id.'/context')->assertNotFound();
        $this->getJson('/api/admin/customer', $firstContext)->assertForbidden();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/admin/customer/'.$customer->id, [], $firstContext)->assertStatus(202);
        $this->getJson('/api/admin/customer/show/'.$customer->id, $firstContext)->assertNotFound();
        $this->getJson('/api/admin/customer/show/'.$customer->id, $secondContext)->assertOk()->assertJsonPath('data.can_manage_account', false);
    }

    public function test_customer_membership_backfill_preserves_existing_staff_memberships(): void
    {
        Sanctum::actingAs($this->user('backfill-directory-owner@example.test'));
        $restaurant = $this->createRestaurant('backfill-directory');
        $customer = $this->user('directory-customer@example.test');
        $staff = $this->user('directory-staff@example.test');
        foreach ([$customer, $staff] as $user) {
            $user->forceFill(['created_for_restaurant_id' => $restaurant->id])->save();
            $user->assignRole(Role::CUSTOMER);
        }
        $restaurant->memberships()->create(['user_id' => $staff->id, 'role_id' => Role::CHEF]);

        $migration = require database_path('migrations/2026_12_24_000001_backfill_restaurant_customer_memberships.php');
        $migration->up();
        $migration->up();

        $this->assertSame(Role::CUSTOMER, (int) $customer->restaurants()->sole()->pivot->role_id);
        $this->assertSame(Role::CHEF, (int) $staff->restaurants()->sole()->pivot->role_id);
    }

    public function test_password_recovery_requires_a_single_use_verified_proof(): void
    {
        Event::fake([SendResetPassword::class]);
        $email = $this->user('recovery@example.test')->email;
        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();
        $pin = Event::dispatched(SendResetPassword::class)->sole()[0]->info['pin'];
        $payload = ['email' => $email, 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password'];
        $this->postJson('/api/auth/forgot-password/reset-password', $payload)->assertUnprocessable();
        $proof = $this->postJson('/api/auth/forgot-password/verify-code', ['email' => $email, 'code' => $pin])
            ->assertOk()->json('reset_token');
        $this->postJson('/api/auth/forgot-password/reset-password', $payload + ['reset_token' => $proof])->assertOk();
        $this->postJson('/api/auth/forgot-password/reset-password', $payload + ['reset_token' => $proof])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'replacement-password'])->assertCreated();
    }

    public function test_legacy_backfill_previews_before_preserving_existing_records(): void
    {
        $legacy = User::create([
            'name' => 'Existing admin', 'email' => 'legacy@example.test', 'username' => 'legacy',
            'password' => Hash::make('example-password'), 'status' => 5,
        ]);
        $legacy->assignRole(Role::ADMIN);
        $branch = Branch::create(['name' => 'Existing branch', 'city' => 'Lagos', 'state' => '', 'address' => 'Main Street', 'zip_code' => '']);

        $this->artisan('restaurants:backfill', ['owner' => $legacy->id])->assertSuccessful();
        $this->assertDatabaseCount('restaurants', 0);
        $this->artisan('restaurants:backfill', ['owner' => $legacy->id, '--apply' => true])->assertSuccessful();
        $restaurant = Restaurant::where('migrated_legacy', true)->sole();
        $this->assertDatabaseHas('branches', ['id' => $branch->id, 'restaurant_id' => $restaurant->id]);
        $this->assertDatabaseHas('restaurant_memberships', ['restaurant_id' => $restaurant->id, 'user_id' => $legacy->id]);
        $this->postJson('/api/auth/login', ['email' => $legacy->email, 'password' => 'example-password'])
            ->assertCreated()->assertJsonPath('restaurant_id', $restaurant->id);
    }

    private function user(string $email): User
    {
        $user = User::create(['name' => 'Restaurant owner', 'email' => $email, 'username' => $email, 'password' => Hash::make('example-password'), 'status' => 5]);
        $user->forceFill(['workspace_registered' => true, 'restaurant_email_verified_at' => now()])->save();

        return $user;
    }

    private function createRestaurant(string $slug): Restaurant
    {
        $response = $this->postJson('/api/restaurants', $this->details($slug))->assertCreated();

        return Restaurant::findOrFail($response->json('restaurant_id'));
    }

    private function details(string $slug): array
    {
        return [
            'name' => $slug, 'slug' => $slug, 'timezone' => 'Africa/Lagos',
            'currency_id' => Currency::where('code', 'NGN')->firstOrFail()->id,
            'branch' => ['name' => 'Main branch', 'address' => '5 Main Street', 'city' => 'Lagos'],
        ];
    }
}
