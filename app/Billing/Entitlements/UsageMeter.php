<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\Limit;
use App\Models\Billing\UsagePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Counts new orders per UTC calendar month. */
class UsageMeter
{
    public function periodStart(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfMonth();
    }

    public function resetsAt(): CarbonImmutable
    {
        return $this->periodStart()->addMonthNoOverflow();
    }

    public function used(int $restaurantId): int
    {
        return (int) $this->period($restaurantId)->value('used');
    }

    /** Call while holding the restaurant lock. */
    public function lockedUsage(int $restaurantId): int
    {
        return (int) $this->period($restaurantId)->lockForUpdate()->value('used');
    }

    /** Call while holding the restaurant lock, in the transaction that creates the order. */
    public function increment(int $restaurantId): int
    {
        $period = $this->period($restaurantId)->lockForUpdate()->first()
            ?? UsagePeriod::create($this->key($restaurantId) + ['used' => 0]);
        $period->increment('used');

        return $period->used;
    }

    /** Call while holding the restaurant lock. */
    public function correct(int $restaurantId, int $used, ?int $actorId, string $reason): bool
    {
        $period = $this->period($restaurantId)->lockForUpdate()->first()
            ?? UsagePeriod::create($this->key($restaurantId) + ['used' => 0]);
        if ($period->used === $used) {
            return false;
        }
        DB::table('usage_corrections')->insert([
            'usage_period_id' => $period->id, 'previous' => $period->used, 'corrected' => $used,
            'actor_id' => $actorId, 'reason' => $reason, 'created_at' => now(),
        ]);
        $period->update(['used' => $used]);

        return true;
    }

    /** Orders recorded this month according to the orders themselves. */
    public function ordersOnRecord(int $restaurantId): int
    {
        $zone = config('app.timezone');

        return DB::table('orders')->where('restaurant_id', $restaurantId)
            ->where('created_at', '>=', $this->periodStart()->setTimezone($zone)->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $this->resetsAt()->setTimezone($zone)->format('Y-m-d H:i:s'))->count();
    }

    private function period(int $restaurantId)
    {
        return UsagePeriod::where($this->key($restaurantId));
    }

    private function key(int $restaurantId): array
    {
        return [
            'restaurant_id' => $restaurantId, 'metric' => Limit::MonthlyOrders->value,
            'period_start' => $this->periodStart()->toDateString(),
        ];
    }
}
