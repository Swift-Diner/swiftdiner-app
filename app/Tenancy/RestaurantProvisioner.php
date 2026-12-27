<?php

namespace App\Tenancy;

use App\Billing\Subscriptions\BillingAccounts;
use App\Enums\Activity;
use App\Enums\Ask;
use App\Enums\CurrencyPosition;
use App\Enums\Role;
use App\Enums\Status;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\Language;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\OrderSetupTableSeeder;
use Database\Seeders\MenuTemplateTableSeeder;
use Database\Seeders\NotificationAlertTableSeeder;
use Database\Seeders\OtpTableSeeder;
use Database\Seeders\ThemeTableSeeder;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RestaurantProvisioner
{
    public function __construct(private RestaurantContext $context, private BillingAccounts $billing) {}

    public function create(User $user, array $attributes, array $location): Restaurant
    {
        return DB::transaction(function () use ($user, $attributes, $location) {
            // Taken before the first insert, so that restaurants created together by one owner wait
            // for each other here instead of deadlocking on the trial claim.
            User::whereKey($user->id)->lockForUpdate()->value('id');
            $restaurant = Restaurant::create($attributes + ['owner_id' => $user->id]);
            $restaurant->memberships()->create(['user_id' => $user->id, 'role_id' => Role::ADMIN]);
            $this->billing->openFor($restaurant, $user);
            $this->context->restaurant = $restaurant;

            try {
                $branch = Branch::create($location + ['state' => '', 'zip_code' => '', 'status' => Status::ACTIVE]);
                $guest = User::create([
                    'name' => 'Walk-in Customer',
                    'username' => 'walk-in-'.$restaurant->id,
                    'password' => Hash::make(Str::random(48)),
                    'is_guest' => Ask::YES,
                    'status' => Status::ACTIVE,
                ]);
                $restaurant->memberships()->create(['user_id' => $guest->id, 'role_id' => Role::CUSTOMER]);
                $restaurant->forceFill(['guest_user_id' => $guest->id])->save();
                $this->initializeSettings($restaurant, $branch, $user);
                $user->forceFill(['last_restaurant_id' => $restaurant->id])->save();
            } finally {
                $this->context->restaurant = null;
            }

            return $restaurant;
        });
    }

    private function initializeSettings(Restaurant $restaurant, Branch $branch, User $owner): void
    {
        $currency = Currency::findOrFail($restaurant->currency_id);
        Settings::group('company')->set([
            'company_name' => $restaurant->name, 'company_email' => $owner->email,
            'company_phone' => '', 'company_address' => $branch->address,
            'company_country_code' => '', 'company_city' => $branch->city, 'company_state' => $branch->state,
            'company_website' => '', 'company_zip_code' => $branch->zip_code,
        ]);
        Settings::group('site')->set([
            'site_default_branch' => $branch->id,
            'site_default_currency' => $currency->id,
            'site_default_currency_symbol' => $currency->symbol,
            'site_currency_position' => CurrencyPosition::LEFT,
            'site_digit_after_decimal_point' => 2,
            'site_default_timezone' => $restaurant->timezone,
            'site_default_language' => Language::oldest('id')->value('id') ?? 1,
            'site_food_preparation_time' => 30,
            'site_date_format' => 'd-m-Y', 'site_time_format' => 'h:i A',
            'site_email_verification' => Activity::ENABLE, 'site_phone_verification' => Activity::DISABLE,
            'site_language_switch' => Activity::ENABLE, 'site_app_debug' => Activity::DISABLE,
            'site_auto_update' => Activity::DISABLE, 'site_online_payment_gateway' => Activity::DISABLE,
            'site_default_sms_gateway' => 0, 'site_copyright' => '', 'site_google_map_key' => '',
        ]);
        app(ThemeTableSeeder::class)->run();
        app(OrderSetupTableSeeder::class)->run();
        app(OtpTableSeeder::class)->run();
        app(MenuTemplateTableSeeder::class)->run();
        app(NotificationAlertTableSeeder::class)->run();
        Settings::group('social_media')->set(array_fill_keys(['social_media_facebook', 'social_media_youtube', 'social_media_instagram', 'social_media_twitter'], ''));
        Settings::group('notification')->set(array_fill_keys([
            'notification_fcm_api_key', 'notification_fcm_auth_domain', 'notification_fcm_project_id',
            'notification_fcm_storage_bucket', 'notification_fcm_messaging_sender_id', 'notification_fcm_app_id',
            'notification_fcm_measurement_id', 'notification_fcm_public_vapid_key', 'notification_fcm_json_file',
        ], ''));
        Settings::group('mail')->set([
            'mail_mailer' => config('mail.default'), 'mail_from_name' => config('mail.from.name'),
            'mail_from_email' => config('mail.from.address'), 'mail_host' => '',
            'mail_port' => '', 'mail_username' => '', 'mail_password' => '', 'mail_encryption' => '',
        ]);
    }
}
