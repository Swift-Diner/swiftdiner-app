<?php

namespace Database\Seeders;

use App\Billing\Catalogue\PlanCatalogue;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanVersion;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Installs the launch tiers with PLACEHOLDER prices. Running it again adds missing tiers and prices, and
 * never touches a plan that already has a price, so prices approved later are safe. Owners can pay these
 * prices only after `php artisan billing:link-prices` has created the plans in Paystack.
 */
class PlanCatalogueSeeder extends Seeder
{
    private const CURRENCY = 'NGN';

    /** Prices are in whole currency units. A year costs ten months. */
    private const PLANS = [
        'starter' => [
            'name' => 'Starter', 'rank' => 10, 'description' => 'QR menus and table orders for one location.',
            'monthly' => 15000, 'yearly' => 150000,
            'features' => [],
            'limits' => ['branches' => 1, 'staff_seats' => 5, 'dining_tables' => 20, 'menu_items' => 100, 'monthly_orders' => 500],
        ],
        'growth' => [
            'name' => 'Growth', 'rank' => 20, 'description' => 'POS, kitchen screens, and reports for a growing restaurant.',
            'monthly' => 45000, 'yearly' => 450000,
            'features' => ['pos', 'kitchen_display', 'order_status_screen', 'detailed_reports', 'report_exports', 'online_diner_payments'],
            'limits' => ['branches' => 5, 'staff_seats' => 20, 'dining_tables' => 150, 'menu_items' => 1000, 'monthly_orders' => 5000],
        ],
        'pro' => [
            'name' => 'Pro', 'rank' => 30, 'description' => 'Higher limits and reports across every branch.',
            'monthly' => 120000, 'yearly' => 1200000,
            'features' => ['pos', 'kitchen_display', 'order_status_screen', 'detailed_reports', 'report_exports', 'consolidated_reports', 'online_diner_payments'],
            'limits' => ['branches' => 25, 'staff_seats' => 100, 'dining_tables' => 750, 'menu_items' => 5000, 'monthly_orders' => 30000],
        ],
    ];

    public function run(PlanCatalogue $catalogue): void
    {
        foreach (self::PLANS as $code => $definition) {
            DB::transaction(function () use ($catalogue, $code, $definition) {
                $plan = Plan::firstOrCreate(['code' => $code], [
                    'name' => $definition['name'], 'rank' => $definition['rank'], 'description' => $definition['description'],
                ]);
                // A draft belongs to the person preparing it, even while it has no prices.
                $decided = $plan->retired_at || $plan->versions()
                    ->where(fn ($versions) => $versions->where('status', PlanVersion::DRAFT)->orWhereHas('prices'))->exists();
                if ($decided) {
                    return;
                }
                $version = $plan->versions()->exists() ? $catalogue->draft($plan)
                    : $catalogue->create($plan, 1, array_fill_keys($definition['features'], true), $definition['limits']);
                $catalogue->publishUnlinked($version, [
                    ['interval' => 'monthly', 'currency' => self::CURRENCY, 'amount' => $definition['monthly'] * 100],
                    ['interval' => 'annually', 'currency' => self::CURRENCY, 'amount' => $definition['yearly'] * 100],
                ]);
            });
        }
    }
}
