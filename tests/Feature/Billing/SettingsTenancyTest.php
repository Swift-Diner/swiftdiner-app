<?php

namespace Tests\Feature\Billing;

use App\Enums\Role;
use App\Enums\SwitchBox;
use App\Models\Currency;
use App\Models\NotificationAlert;
use App\Models\PaymentGateway;
use App\Models\Platform\PlatformStaff;
use App\Platform\PlatformRole;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class SettingsTenancyTest extends BillingTestCase
{
    public function test_platform_settings_require_the_platform_administrator_and_ignore_tenant_headers(): void
    {
        $owner = $this->user('owner@example.test');
        $restaurant = $this->restaurant($owner, 'restaurant');
        $permission = ['X-Restaurant-Id' => $restaurant->id];
        $this->actAs($owner);
        $this->getJson('/api/admin/setting/notification', $permission)->assertNotFound();
        $this->getJson('/api/platform/settings/theme', $permission)->assertForbidden();

        $support = $this->user('support@example.test');
        PlatformStaff::create(['user_id' => $support->id, 'role' => PlatformRole::Support]);
        $this->app['auth']->forgetGuards();
        $this->withToken($support->createToken('test')->plainTextToken)->getJson('/api/platform/settings/currency', $permission)->assertForbidden();

        $admin = $this->user('platform@example.test');
        PlatformStaff::create(['user_id' => $admin->id, 'role' => PlatformRole::Administrator]);
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('test')->plainTextToken);
        foreach (['theme', 'currency', 'site', 'otp', 'notification', 'language', 'sms-gateway', 'payment-gateway', 'license'] as $setting) {
            $this->getJson('/api/platform/settings/'.$setting, $permission)->assertOk();
        }
        $this->putJson('/api/platform/settings/otp', ['otp_type' => '5', 'otp_digit_limit' => 6, 'otp_expire_time' => 10], $permission)->assertOk();
        $this->assertDatabaseHas('settings', ['group' => 'otp', 'key' => 'otp_digit_limit', 'settingable_id' => null]);
        $this->assertDatabaseMissing('settings', ['group' => 'otp', 'settingable_id' => $restaurant->id]);
    }

    public function test_platform_branding_is_shared_by_restaurants_and_rendered_on_the_admin_shell(): void
    {
        $admin = $this->user('platform@example.test');
        PlatformStaff::create(['user_id' => $admin->id, 'role' => PlatformRole::Administrator]);
        $first = $this->restaurant($admin, 'first');
        $second = $this->restaurant($admin, 'second');
        Storage::fake(config('media-library.disk_name'));
        $this->withToken($admin->createToken('test')->plainTextToken);
        $headers = ['Accept' => 'application/json', 'X-Restaurant-Id' => $first->id];
        $this->getJson('/api/platform/settings/theme', $headers)->assertOk()
            ->assertJsonPath('data.theme_logo_uploaded', false)->assertJsonPath('data.theme_primary_color', '#1772FF');
        $this->postJson('/api/platform/settings/theme', ['theme_primary_color' => 'tomato'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('theme_primary_color');
        $branding = $this->post('/api/platform/settings/theme', [
            'theme_logo' => UploadedFile::fake()->image('platform-logo.png', 128, 43),
            'theme_favicon_logo' => UploadedFile::fake()->image('platform-icon.png', 120, 120),
            'theme_primary_color' => '#0f6b4c',
        ], $headers)->assertOk()->assertJsonPath('data.theme_primary_color', '#0F6B4C')
            ->assertJsonPath('data.theme_logo_uploaded', true)->json('data');
        $this->assertStringContainsString('platform-logo.png', $branding['theme_logo']);
        $this->assertStringContainsString('platform-icon.png', $branding['theme_favicon_logo']);
        foreach ([$first, $second] as $restaurant) {
            $this->getJson('/api/frontend/setting', ['X-Restaurant-Id' => $restaurant->id])
                ->assertOk()->assertJsonPath('data.theme_logo', $branding['theme_logo'])
                ->assertJsonPath('data.theme_favicon_logo', $branding['theme_favicon_logo'])
                ->assertJsonPath('data.theme_primary_color', '#0F6B4C');
        }
        $this->withoutVite()->get('/platform/settings/theme')->assertOk()
            ->assertSee('<title>'.config('billing.platform.name').' | Platform Admin</title>', false)
            ->assertSee('href="'.$branding['theme_favicon_logo'].'"', false)
            ->assertSee('style="--brand: 15 107 76"', false);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'platform.settings.theme.update', 'actor_id' => $admin->id]);
    }

    public function test_operations_tables_and_alerts_use_the_selected_restaurant(): void
    {
        $owner = $this->user('owner@example.test');
        $first = $this->restaurant($owner, 'first');
        $second = $this->restaurant($owner, 'second');
        $a = ['X-Restaurant-Id' => $first->id];
        $b = ['X-Restaurant-Id' => $second->id];
        Settings::group('site')->set(['site_food_preparation_time' => 25, 'site_default_language' => 8]);
        $this->actAs($owner);
        $data = [
            'site_default_branch' => $this->branch($second)->id,
            'site_default_currency' => Currency::where('code', 'NGN')->value('id'),
            'site_default_timezone' => 'Africa/Lagos',
            'site_food_preparation_time' => 45,
        ];
        $this->putJson('/api/admin/setting/operations', $data, $a)->assertUnprocessable()->assertJsonValidationErrors('site_default_branch');
        $this->putJson('/api/admin/setting/operations', $data, $b)->assertOk()->assertJsonPath('settings.site_default_timezone', 'Africa/Lagos');
        $this->getJson('/api/frontend/setting', $b)->assertOk()->assertJsonPath('data.site_default_currency_symbol', '₦')
            ->assertJsonPath('data.site_food_preparation_time', 45)->assertJsonPath('data.site_default_language', 8);
        $this->getJson('/api/frontend/setting', $a)->assertOk()->assertJsonPath('data.site_default_currency_symbol', '$')
            ->assertJsonPath('data.site_food_preparation_time', 25);

        $firstTable = $this->table($first);
        $secondTable = $this->table($second);
        $this->getJson('/api/admin/dining-table', $a)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $firstTable->id);
        $this->getJson('/api/admin/dining-table/show/'.$secondTable->id, $a)->assertNotFound();
        $this->postJson('/api/admin/dining-table', ['name' => 'Table 2', 'size' => 2, 'status' => 5, 'branch_id' => $this->branch($second)->id], $a)
            ->assertUnprocessable()->assertJsonValidationErrors('branch_id');

        $firstAlert = $this->within($first, fn () => NotificationAlert::sole());
        $secondAlert = $this->within($second, fn () => NotificationAlert::sole());
        $this->putJson('/api/admin/setting/notification-alert', [
            'type' => 'mail',
            $firstAlert->id => 'Foreign alert',
            'mail'.$firstAlert->id => SwitchBox::ON,
            $secondAlert->id => 'Second restaurant alert',
            'mail'.$secondAlert->id => SwitchBox::ON,
        ], $b)->assertOk();
        $this->assertDatabaseHas('notification_alerts', ['id' => $firstAlert->id, 'mail' => SwitchBox::OFF]);
        $this->assertDatabaseHas('notification_alerts', ['id' => $secondAlert->id, 'mail_message' => 'Second restaurant alert', 'mail' => SwitchBox::ON]);
    }

    public function test_restaurant_theme_is_scoped_to_its_dashboard_and_public_table_pages(): void
    {
        $owner = $this->user('owner@example.test');
        $a = $this->restaurant($owner, 'first');
        $b = $this->restaurant($owner, 'second');
        $tableA = $this->table($a);
        $tableB = $this->table($b);
        $selected = ['X-Restaurant-Id' => $a->id];
        Storage::fake(config('media-library.disk_name'));
        Settings::group('theme')->set('theme_primary_color', '#243B55');
        $this->actAs($owner);

        $this->getJson('/api/admin/setting/theme', $selected)->assertOk()
            ->assertJsonPath('data.theme_primary_color', '#243B55');
        $this->postJson('/api/admin/setting/theme', ['theme_primary_color' => 'orange'], $selected)
            ->assertUnprocessable()->assertJsonValidationErrors('theme_primary_color');

        $theme = $this->post('/api/admin/setting/theme', [
            'theme_logo' => UploadedFile::fake()->image('first-logo.png', 120, 60),
            'theme_primary_color' => '#0f6b4c',
        ], $selected + ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.theme_primary_color', '#0F6B4C')
            ->assertJsonPath('data.theme_logo_uploaded', true)->json('data');
        $this->assertStringContainsString('first-logo.png', $theme['theme_logo']);
        $this->post('/api/admin/setting/theme', [
            'theme_favicon_logo' => UploadedFile::fake()->image('icon.png', 120, 120),
        ], $selected + ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonValidationErrors('theme_favicon_logo');

        $this->getJson('/api/frontend/setting', $selected)->assertOk()
            ->assertJsonPath('data.theme_primary_color', '#0F6B4C')
            ->assertJsonPath('data.platform_branding.theme_primary_color', '#243B55');
        $this->getJson('/api/frontend/setting', ['X-Restaurant-Id' => $b->id])->assertOk()
            ->assertJsonPath('data.theme_primary_color', '#243B55')->assertJsonMissing(['theme_logo' => $theme['theme_logo']]);

        $staff = $this->user('waiter@example.test');
        $this->staff($a, $staff);
        $this->actAs($staff);
        $this->getJson('/api/admin/setting/theme', $selected)->assertForbidden();
        $this->postJson('/api/admin/setting/theme', ['theme_primary_color' => '#123456'], $selected)->assertForbidden();
        $this->postJson('/api/admin/setting/theme', ['theme_primary_color' => '#123456'], ['X-Restaurant-Id' => $b->id])->assertForbidden();
        $this->getJson('/api/frontend/setting', $selected)->assertOk()->assertJsonPath('data.theme_primary_color', '#0F6B4C');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/frontend/setting', ['X-Dining-Table' => $tableA->slug])->assertOk()
            ->assertJsonPath('data.theme_logo', $theme['theme_logo'])->assertJsonPath('data.theme_primary_color', '#0F6B4C');
        $this->getJson('/api/frontend/setting', ['X-Dining-Table' => $tableB->slug])->assertOk()
            ->assertJsonPath('data.theme_primary_color', '#243B55')->assertJsonMissing(['theme_logo' => $theme['theme_logo']]);
        $this->withoutVite()->get('/menu/'.$tableA->slug)->assertOk()
            ->assertSee('style="--brand: 15 107 76"', false)->assertSee('first-logo.png');
        $this->get('/menu/'.$tableB->slug)->assertOk()->assertSee('style="--brand: 36 59 85"', false)->assertDontSee('first-logo.png');
        $this->get('/platform/overview')->assertOk()->assertSee('style="--brand: 36 59 85"', false)->assertDontSee('first-logo.png');
    }

    public function test_restaurant_role_permissions_do_not_modify_the_shared_role(): void
    {
        $owner = $this->user('owner@example.test');
        $first = $this->restaurant($owner, 'first');
        $second = $this->restaurant($owner, 'second');
        $permissionIds = DB::table('role_has_permissions')->where('role_id', Role::WAITER)->pluck('permission_id')->sort()->values()->all();
        $this->actAs($owner);
        $this->putJson('/api/admin/setting/permission/'.Role::WAITER, ['permissions' => []], ['X-Restaurant-Id' => $first->id])->assertSuccessful();
        $this->assertSame($permissionIds, DB::table('role_has_permissions')->where('role_id', Role::WAITER)->pluck('permission_id')->sort()->values()->all());
        $this->assertDatabaseHas('restaurant_role_permissions', ['restaurant_id' => $first->id, 'role_id' => Role::WAITER]);
        $this->assertDatabaseMissing('restaurant_role_permissions', ['restaurant_id' => $second->id, 'role_id' => Role::WAITER]);
    }

    public function test_restaurant_reporting_lists_payment_methods_without_options(): void
    {
        $owner = $this->user('owner@example.test');
        $restaurant = $this->restaurant($owner, 'restaurant');
        $this->within($restaurant, function () {
            $gateway = PaymentGateway::create(['name' => 'Paystack', 'slug' => 'paystack', 'status' => 5]);
            $gateway->gatewayOptions()->create(['type' => 5, 'option' => 'paystack_secret_key', 'value' => 'fixture-secret']);
        });
        $this->actAs($owner);
        $this->getJson('/api/admin/setting/payment-methods', ['X-Restaurant-Id' => $restaurant->id])
            ->assertOk()->assertJsonPath('data.0.slug', 'paystack')->assertJsonMissingPath('data.0.options');
    }
}
