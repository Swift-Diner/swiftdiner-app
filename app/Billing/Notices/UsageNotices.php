<?php

namespace App\Billing\Notices;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class UsageNotices
{
    public function __construct(private BillingNotifier $notifier) {}

    public function orderUsage(int $restaurantId, int $used, int $limit, CarbonInterface $periodStart): void
    {
        $threshold = match (true) {
            $used >= $limit => 100,
            $used * 100 >= $limit * 80 => 80,
            default => null,
        };
        if (!$threshold) {
            return;
        }

        $name = DB::table('restaurants')->where('id', $restaurantId)->value('name');
        $reset = $periodStart->copy()->addMonthNoOverflow()->format('j F Y');
        $this->notifier->once($restaurantId, 'order_usage_'.$threshold, $periodStart->format('Y-m'),
            $threshold === 100 ? "{$name} has reached its monthly order limit" : "{$name} has used 80% of its monthly orders",
            [
                "{$name} has taken {$used} of the {$limit} new orders included this month.",
                $threshold === 100
                    ? "Your menu stays visible and staff can finish existing orders. A larger plan restores new orders immediately, or the count resets on {$reset} (UTC)."
                    : "The count resets on {$reset} (UTC). You can move to a larger plan at any time.",
            ], toOwner: true);
    }
}
