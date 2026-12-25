<?php

namespace App\Tenancy;

use Dipokhalder\Settings\Settings;
use Illuminate\Database\Eloquent\Builder;

class RestaurantSettings extends Settings
{
    public function group(string $name): Settings
    {
        if ($restaurant = app(RestaurantContext::class)->restaurant) {
            $this->for($restaurant);
        }

        return parent::group($name);
    }

    public function resolveCacheKey(string|null|array $keys): string
    {
        return parent::resolveCacheKey($keys).'&restaurant='.app(RestaurantContext::class)->id();
    }

    public static function scope(Builder $query): void
    {
        $restaurant = app(RestaurantContext::class)->restaurant;
        $query->where('settingable_type', $restaurant?->getMorphClass())
            ->where('settingable_id', $restaurant?->id);
    }
}
