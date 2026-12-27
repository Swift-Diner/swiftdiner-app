<?php

namespace App\Billing\Subscriptions;

use App\Billing\Provider\ProviderException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Runs one provider conversation per restaurant at a time. Database rows are only locked while
 * results are saved, so a slow provider never holds up orders.
 */
class RestaurantBillingLock
{
    private array $held = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(int $restaurantId, Closure $work): mixed
    {
        if (isset($this->held[$restaurantId])) {
            return $work();
        }

        try {
            return Cache::lock('billing:restaurant:'.$restaurantId, 180)->block(20, function () use ($restaurantId, $work) {
                $this->held[$restaurantId] = true;
                try {
                    return $work();
                } finally {
                    unset($this->held[$restaurantId]);
                }
            });
        } catch (LockTimeoutException $exception) {
            throw new ProviderException('Another billing change is still running for this restaurant.', previous: $exception);
        }
    }
}
