<?php

namespace App\Tenancy;

use App\Models\Branch;
use App\Enums\Status;
use App\Models\Restaurant;
use App\Models\RestaurantMembership;
use Illuminate\Support\Arr;
use Dipokhalder\Settings\Facades\Settings;

class RestaurantContext
{
    public ?Restaurant $restaurant = null;

    public ?RestaurantMembership $membership = null;

    public ?int $branchId = null;

    public ?int $tableId = null;

    public bool $legacyAdmin = false;

    private array $siteByRestaurant = [];

    public function id(): ?int
    {
        return $this->restaurant?->id;
    }

    public function forRestaurant(Restaurant $restaurant, callable $work): mixed
    {
        $previous = $this->restaurant;
        $this->restaurant = $restaurant;
        try {
            return $work();
        } finally {
            $this->restaurant = $previous;
        }
    }

    public function site(string $name, mixed $fallback = null): mixed
    {
        return $this->siteSettings()[$name] ?? $fallback;
    }

    public function siteSettings(): array
    {
        return $this->siteByRestaurant[$this->id() ?? 0] ??= $this->loadSiteSettings();
    }

    public function forgetSiteSettings(): void
    {
        unset($this->siteByRestaurant[$this->id() ?? 0]);
    }

    private function loadSiteSettings(): array
    {
        $settings = Settings::group('site')->all();
        if (!$this->restaurant) {
            return $settings;
        }

        $operational = Arr::only(Settings::restaurantSite()->all(), ['site_default_branch', 'site_food_preparation_time']);
        $operational['site_default_branch'] ??= Branch::withoutGlobalScope('assigned-branches')->oldest('id')
            ->where('status', Status::ACTIVE)->whereNull('archived_at')->value('id');

        return [
            'site_default_currency' => $this->restaurant->currency_id,
            'site_default_currency_symbol' => $this->restaurant->currency?->symbol,
            'site_default_timezone' => $this->restaurant->timezone,
        ] + $operational + $settings;
    }
}
