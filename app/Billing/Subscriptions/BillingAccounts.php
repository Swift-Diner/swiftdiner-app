<?php

namespace App\Billing\Subscriptions;

use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\Enforcement;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\RestaurantSuspension;
use App\Models\Billing\Subscription;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Opens a restaurant's billing account and gives an owner their one trial. */
class BillingAccounts
{
    public function __construct(private SubscriptionBook $book, private UsageMeter $usage) {}

    /** Call inside the transaction that creates the restaurant. */
    public function openFor(Restaurant $restaurant, User $owner): BillingAccount
    {
        $account = $this->open($restaurant, $owner->name, $owner->email, Enforcement::tryFrom((string) config('billing.new_restaurant_enforcement')) ?? Enforcement::Report);
        if ($owner->restaurant_email_verified_at && !$this->hasOwnedAnotherRestaurant($restaurant->id, $owner->id) && $version = $this->trialPlan()) {
            $this->claimTrial($account, $owner->id, $version);
        }

        return $account;
    }

    /**
     * Gives a restaurant from before billing its account. Nothing is blocked there until enforcement is
     * switched on, and orders already taken this month count. Call while holding the restaurant lock.
     */
    public function adopt(Restaurant $restaurant): BillingAccount
    {
        $owner = User::find($restaurant->owner_id);
        $account = $this->open($restaurant, $owner?->name, $owner?->email, Enforcement::Report);
        // Deleted orders were counted when they were placed, so the count never goes down here.
        $this->usage->correct($restaurant->id, max($this->usage->lockedUsage($restaurant->id), $this->usage->ordersOnRecord($restaurant->id)), null, 'Backfill from existing orders');

        return $account;
    }

    public function ensure(int $restaurantId): void
    {
        DB::transaction(function () use ($restaurantId) {
            $restaurant = Restaurant::lockForUpdate()->findOrFail($restaurantId);
            if (!BillingAccount::where('restaurant_id', $restaurantId)->exists()) {
                $this->adopt($restaurant);
            }
        });
    }

    /** The plan this restaurant's owner can still try for free, or null. Each owner and each restaurant gets one trial. */
    public function availableTrial(Restaurant $restaurant): ?PlanVersion
    {
        $unavailable = !User::whereKey($restaurant->owner_id)->whereNotNull('restaurant_email_verified_at')->exists()
            || DB::table('trial_claims')->where('user_id', $restaurant->owner_id)->orWhere('restaurant_id', $restaurant->id)->exists()
            || Subscription::where('restaurant_id', $restaurant->id)->exists()
            || RestaurantSuspension::where('restaurant_id', $restaurant->id)->whereNull('lifted_at')->exists();

        return $unavailable ? null : $this->trialPlan();
    }

    public function startTrial(int $restaurantId, User $owner): Subscription
    {
        return DB::transaction(function () use ($restaurantId, $owner) {
            // The owner is locked before the restaurant, in the same order as when a restaurant is created.
            User::whereKey($owner->id)->lockForUpdate()->value('id');
            $restaurant = Restaurant::lockForUpdate()->findOrFail($restaurantId);
            $version = (int) $restaurant->owner_id === $owner->id ? $this->availableTrial($restaurant) : null;
            if (!$version) {
                throw $this->trialRefused();
            }
            $this->ensure($restaurantId);

            return $this->book->write($restaurantId, fn (BillingAccount $account) => $this->claimTrial($account, $owner->id, $version) ?? throw $this->trialRefused());
        }, 3);
    }

    public function open(Restaurant $restaurant, ?string $name, ?string $email, Enforcement $enforcement): BillingAccount
    {
        return BillingAccount::firstOrCreate(['restaurant_id' => $restaurant->id],
            ['contact_name' => $name, 'contact_email' => $email, 'enforcement' => $enforcement]);
    }

    /** The new owner should confirm who receives invoices. The subscription and its dates stay as they are. */
    public function reviewAfterTransfer(int $restaurantId, User $owner): void
    {
        BillingAccount::where('restaurant_id', $restaurantId)->update([
            'contact_name' => $owner->name, 'contact_email' => $owner->email, 'contact_review_required_at' => now(),
        ]);
    }

    private function claimTrial(BillingAccount $account, int $ownerId, PlanVersion $version): ?Subscription
    {
        // The unique owner decides a race: the second insert waits for the first and then adds nothing.
        $claimed = DB::table('trial_claims')->insertOrIgnore([
            'user_id' => $ownerId, 'restaurant_id' => $account->restaurant_id, 'claimed_at' => now(),
        ]);

        return $claimed ? $this->book->startTrial($account, $version, now()->addDays(config('billing.trial.days'))) : null;
    }

    private function trialPlan(): ?PlanVersion
    {
        $version = Plan::where('code', config('billing.trial.plan'))->whereNull('retired_at')->first()?->currentVersion();
        if (!$version) {
            Log::warning('No published plan is available for trials.');
        }

        return $version;
    }

    private function trialRefused(): BillingRefusal
    {
        return new BillingRefusal('A free trial is not available for this restaurant. Each owner can use one trial.', 'trial_unavailable');
    }

    private function hasOwnedAnotherRestaurant(int $restaurantId, int $ownerId): bool
    {
        return Restaurant::where('owner_id', $ownerId)->whereKeyNot($restaurantId)->exists()
            || DB::table('restaurant_ownership_transfers')->where('previous_owner_id', $ownerId)->exists();
    }
}
