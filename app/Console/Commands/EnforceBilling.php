<?php

namespace App\Console\Commands;

use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Enums\Enforcement;
use App\Models\Restaurant;
use App\Platform\PlatformActor;
use App\Platform\RestaurantAdministration;
use Illuminate\Console\Command;

class EnforceBilling extends Command
{
    protected $signature = 'billing:enforce {restaurant : Restaurant ID} {--off : Return to report-only mode} {--reason=Billing rollout}';

    protected $description = 'Turn plan limits on for one restaurant, or return it to report-only mode';

    public function handle(RestaurantAdministration $restaurants, EntitlementResolver $resolver, PlatformActor $actor): int
    {
        $restaurant = Restaurant::find($this->argument('restaurant'));
        if (!$restaurant) {
            $this->error('No restaurant has this ID.');

            return self::FAILURE;
        }
        $mode = $this->option('off') ? Enforcement::Report : Enforcement::Enforce;
        $entitlements = $resolver->resolve($restaurant->id);
        if ($mode === Enforcement::Enforce && !$entitlements->isOpen()
            && !$this->confirm("{$restaurant->name} has no active plan, so new orders will stop immediately. Continue?", false)) {
            return self::FAILURE;
        }
        $actor->becomeConsole();
        $restaurants->setEnforcement($restaurant, $mode, (string) $this->option('reason'));
        $this->info("{$restaurant->name} is now in {$mode->value} mode.");

        return self::SUCCESS;
    }
}
