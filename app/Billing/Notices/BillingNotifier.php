<?php

namespace App\Billing\Notices;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Sends each billing message at most once per restaurant, event, and period. */
class BillingNotifier
{
    /** @param  list<string>  $lines */
    public function once(int $restaurantId, string $event, string $period, string $subject, array $lines, string $actionLabel = 'Open billing', bool $toOwner = false): bool
    {
        $key = ['restaurant_id' => $restaurantId, 'event' => $event, 'period_key' => $period];
        if (DB::table('billing_reminders')->where($key)->exists()) {
            return false;
        }
        $email = $this->recipient($restaurantId, $toOwner);
        if (!$email || !DB::table('billing_reminders')->insertOrIgnore($key + ['created_at' => now()])) {
            return false;
        }

        try {
            Notification::route('mail', $email)->notify(new BillingNotice($subject, $lines, $actionLabel, url('/billing?restaurant='.$restaurantId)));
        } catch (Throwable $exception) {
            // Forget the attempt so that the next scheduled run can try again.
            DB::table('billing_reminders')->where($key)->delete();
            report($exception);

            return false;
        }

        return true;
    }

    private function recipient(int $restaurantId, bool $toOwner): ?string
    {
        $owner = fn () => DB::table('restaurants')->join('users', 'users.id', '=', 'restaurants.owner_id')
            ->where('restaurants.id', $restaurantId)->value('users.email');

        return $toOwner ? $owner()
            : (DB::table('restaurant_billing_accounts')->where('restaurant_id', $restaurantId)->value('contact_email') ?: $owner());
    }
}
