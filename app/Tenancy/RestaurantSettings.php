<?php

namespace App\Tenancy;

use Dipokhalder\Settings\Settings;
use Illuminate\Database\Eloquent\Builder;

class RestaurantSettings extends Settings
{
    public const PLATFORM_GROUPS = ['site', 'theme', 'otp', 'notification', 'license'];

    public function group(string $name): Settings
    {
        $this->filter->clear();
        if (!in_array($name, self::PLATFORM_GROUPS, true) && ($restaurant = app(RestaurantContext::class)->restaurant)) {
            $this->for($restaurant);
        }

        return parent::group($name);
    }

    public function restaurantSite(): Settings
    {
        $this->filter->clear();
        return parent::group('site')->for(app(RestaurantContext::class)->restaurant);
    }

    public function get(string|array $key, mixed $default = null): mixed
    {
        try {
            return parent::get($key, $default);
        } finally {
            $this->filter->clear();
        }
    }

    public function all()
    {
        try {
            return parent::all();
        } finally {
            $this->filter->clear();
        }
    }

    public function resolveCacheKey(string|null|array $keys): string
    {
        return parent::resolveCacheKey($keys).'&restaurant='.$this->filter->getModel()?->getKey();
    }

    public static function platformScope(Builder $query): void
    {
        $query->whereNull('settingable_type')->whereNull('settingable_id');
    }

    public function set(string|array $key, mixed $value = null): void
    {
        // Forms write a group at once, while callers also cache individual keys.
        if (config('settings.cache.enabled')) {
            $this->cache->forget($this->resolveCacheKey(null));
            foreach (is_array($key) ? array_keys($key) : [$key] as $name) {
                $this->cache->forget($this->resolveCacheKey($name));
            }
            $this->cache->forget($this->resolveCacheKey($key));
        }

        parent::set($key, $value);
    }
}
