<?php

namespace App\Tenancy;

use App\Billing\Subscriptions\BillingAccounts;
use App\Enums\Ask;
use App\Enums\Role;
use App\Enums\Status;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\OrderSetupTableSeeder;
use Database\Seeders\MenuTemplateTableSeeder;
use Database\Seeders\NotificationAlertTableSeeder;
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
        Settings::group('company')->set([
            'company_name' => $restaurant->name, 'company_email' => $owner->email,
            'company_phone' => '', 'company_address' => $branch->address,
            'company_country_code' => '', 'company_city' => $branch->city, 'company_state' => $branch->state,
            'company_website' => '', 'company_zip_code' => $branch->zip_code,
        ]);
        Settings::restaurantSite()->set([
            'site_default_branch' => $branch->id,
        ]);
        app(OrderSetupTableSeeder::class)->run();
        app(MenuTemplateTableSeeder::class)->run();
        app(NotificationAlertTableSeeder::class)->run();
        Settings::group('social_media')->set(array_fill_keys(['social_media_facebook', 'social_media_youtube', 'social_media_instagram', 'social_media_twitter'], ''));
        Settings::group('mail')->set([
            'mail_mailer' => config('mail.default'), 'mail_from_name' => config('mail.from.name'),
            'mail_from_email' => config('mail.from.address'), 'mail_host' => '',
            'mail_port' => '', 'mail_username' => '', 'mail_password' => '', 'mail_encryption' => '',
        ]);
    }
}
