<?php

namespace App\Providers;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Paystack\PaystackBillingProvider;
use App\Billing\Subscriptions\RestaurantBillingLock;
use App\Platform\PlatformActor;
use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantPresenceVerifier;
use App\Tenancy\RestaurantSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(RestaurantContext::class);
        $this->app->scoped(RestaurantBillingLock::class);
        $this->app->scoped(PlatformActor::class);
        $this->app->bind(BillingProvider::class, PaystackBillingProvider::class);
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
        // Covers every route that takes a token, including those that never look at the account status.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $isValid) => $isValid && !$token->tokenable?->platform_suspended_at);
    }
}
