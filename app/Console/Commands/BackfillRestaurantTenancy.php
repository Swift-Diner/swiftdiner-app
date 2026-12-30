<?php

namespace App\Console\Commands;

use App\Enums\Ask;
use App\Enums\Role;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\Restaurant;
use App\Models\SmsGateway;
use App\Models\User;
use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantTables;
use App\Tenancy\RestaurantSettings;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class BackfillRestaurantTenancy extends Command
{
    protected $signature = 'restaurants:backfill {owner : Existing administrator user ID} {--slug=legacy-restaurant} {--apply : Transfer the existing operational data}';

    protected $description = 'Preview or migrate the single-restaurant installation into one restaurant workspace';

    public function handle(RestaurantContext $context): int
    {
        if (Restaurant::where('migrated_legacy', true)->exists()) {
            $this->info('The existing restaurant was already migrated.');

            return self::SUCCESS;
        }

        $owner = User::find($this->argument('owner'));
        if (!$owner || $owner->status !== Status::ACTIVE || !$owner->hasRole(Role::ADMIN)) {
            $this->error('Choose an active administrator as the existing restaurant owner.');

            return self::FAILURE;
        }
        $slug = (string) $this->option('slug');
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) || strlen($slug) > 100 || Restaurant::where('slug', $slug)->exists()) {
            $this->error('Choose an unused lowercase restaurant slug.');

            return self::FAILURE;
        }

        $tables = array_diff(RestaurantTables::OWNED, ['sms_gateways']);
        $legacyRows = fn ($table) => DB::table($table)->whereNull('restaurant_id')
            ->when($table === 'gateway_options', fn ($rows) => $rows->where('model_type', '!=', (new SmsGateway())->getMorphClass()));
        $counts = collect($tables)->mapWithKeys(fn ($table) => [$table => $legacyRows($table)->count()]);
        $this->table(['Table', 'Existing records'], $counts->map(fn ($count, $table) => [$table, $count])->values()->all());
        if (!$this->option('apply')) {
            $this->info('Preview only. Use --apply during the restaurant cutover.');

            return self::SUCCESS;
        }

        $currency = Currency::find(Settings::group('site')->get('site_default_currency')) ?? Currency::where('code', 'USD')->firstOrFail();
        $attributes = [
            'name' => Settings::group('company')->get('company_name') ?: 'SwiftDinner',
            'slug' => $slug,
            'timezone' => Settings::group('site')->get('site_default_timezone') ?: 'UTC',
            'currency_id' => $currency->id,
            'owner_id' => $owner->id,
        ];

        $restaurant = DB::transaction(function () use ($attributes, $context, $owner, $tables, $legacyRows) {
            $restaurant = Restaurant::create($attributes);
            foreach ($tables as $table) {
                $legacyRows($table)->update(['restaurant_id' => $restaurant->id]);
            }

            $branchIds = DB::table('branches')->where('restaurant_id', $restaurant->id)->pluck('id');
            $staff = User::with('roles')->where('status', Status::ACTIVE)->whereNull('created_for_restaurant_id')
                ->whereHas('roles', fn ($roles) => $roles->whereIn('roles.id', [Role::ADMIN, Role::BRANCH_MANAGER, Role::POS_OPERATOR, Role::WAITER, Role::CHEF, Role::STUFF]))
                ->get();
            foreach ($staff as $user) {
                $membership = $restaurant->memberships()->create([
                    'user_id' => $user->id, 'role_id' => $user->id === $owner->id ? Role::ADMIN : $user->roles->first()->id,
                ]);
                $membership->branches()->sync($user->branch_id ? $branchIds->filter(fn ($id) => $id === $user->branch_id) : $branchIds);
                if (!$user->last_restaurant_id) {
                    $user->forceFill(['last_restaurant_id' => $restaurant->id])->save();
                }
            }
            User::whereNull('created_for_restaurant_id')->role(Role::CUSTOMER)
                ->whereNotIn('id', $staff->modelKeys())->where('workspace_registered', false)
                ->select('id')->chunkById(500, function ($customers) use ($restaurant) {
                    User::whereKey($customers->modelKeys())->update(['created_for_restaurant_id' => $restaurant->id]);
                    $timestamp = now();
                    DB::table('restaurant_memberships')->insertOrIgnore($customers->map(fn (User $customer) => [
                        'restaurant_id' => $restaurant->id, 'user_id' => $customer->id,
                        'role_id' => Role::CUSTOMER, 'created_at' => $timestamp, 'updated_at' => $timestamp,
                    ])->all());
                });

            $settings = DB::table('settings')->whereNull('settingable_type')->whereNull('settingable_id')
                ->whereNotIn('group', [...RestaurantSettings::PLATFORM_GROUPS, 'mail']);
            $settings->update(['settingable_type' => $restaurant->getMorphClass(), 'settingable_id' => $restaurant->id]);
            $context->restaurant = $restaurant;
            try {
                $defaultBranch = Settings::group('site')->get('site_default_branch');
                $preparationTime = Settings::group('site')->get('site_food_preparation_time', 30);
                Settings::restaurantSite()->set([
                    'site_default_branch' => $branchIds->contains($defaultBranch) ? $defaultBranch : $branchIds->first(),
                    'site_food_preparation_time' => $preparationTime,
                ]);
                $guest = User::create([
                    'name' => 'Walk-in Customer', 'username' => 'walk-in-'.$restaurant->id,
                    'is_guest' => Ask::YES, 'password' => Hash::make(Str::random(48)),
                ]);
                $restaurant->memberships()->create(['user_id' => $guest->id, 'role_id' => Role::CUSTOMER]);
                $restaurant->forceFill(['guest_user_id' => $guest->id, 'migrated_legacy' => true])->save();
            } finally {
                $context->restaurant = null;
            }

            return $restaurant;
        });

        $this->info('Migrated the existing instance to restaurant '.$restaurant->id.'.');

        return self::SUCCESS;
    }
}
