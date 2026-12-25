<?php

namespace App\Providers;

use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantPresenceVerifier;
use App\Tenancy\RestaurantSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(RestaurantContext::class);
        $this->app->extend('validation.presence', fn ($verifier, $app) => new RestaurantPresenceVerifier($app['db']));
        $this->app->bind('settings', function () {
            $repository = config('settings.repositories.'.config('settings.default').'.handler');

            return new RestaurantSettings(new $repository, Cache::store(config('settings.cache.store')));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
