<?php

namespace App\Billing\Subscriptions;

use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use App\Models\Restaurant;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

/** Every change to a restaurant's effective subscription is saved here, under the restaurant row lock. */
class SubscriptionBook
{
    /**
     * @template T
     *
     * @param  Closure(BillingAccount): T  $write
     * @return T
     */
    public function write(int $restaurantId, Closure $write): mixed
    {
        return DB::transaction(function () use ($restaurantId, $write) {
            Restaurant::lockForUpdate()->findOrFail($restaurantId);

            return $write(BillingAccount::with('currentSubscription')->where('restaurant_id', $restaurantId)->lockForUpdate()->firstOrFail());
        });
    }

    public function startTrial(BillingAccount $account, PlanVersion $version, CarbonInterface $endsAt): Subscription
    {
        return $this->replace($account, [
            'plan_version_id' => $version->id, 'source' => SubscriptionSource::Trial, 'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => $endsAt, 'current_period_start' => now(), 'current_period_end' => $endsAt,
        ]);
    }

    public function startPaid(BillingAccount $account, PlanPrice $price, CarbonInterface $start, CarbonInterface $end, bool $providerSetup): Subscription
    {
        return $this->replace($account, [
            'plan_version_id' => $price->plan_version_id, 'plan_price_id' => $price->id,
            'source' => SubscriptionSource::Paystack, 'status' => SubscriptionStatus::Active,
            'current_period_start' => $start, 'current_period_end' => $end, 'grace_ends_at' => $this->graceAfter($end),
            'provider_setup_required' => $providerSetup,
        ]);
    }

    /** Access that platform staff assign for a fixed period without payment. */
    public function assign(BillingAccount $account, PlanVersion $version, CarbonInterface $endsAt): Subscription
    {
        return $this->replace($account, [
            'plan_version_id' => $version->id, 'source' => SubscriptionSource::Platform, 'status' => SubscriptionStatus::Active,
            'current_period_start' => now(), 'current_period_end' => $endsAt,
        ]);
    }

    public function renew(Subscription $subscription, CarbonInterface $start, CarbonInterface $end): void
    {
        $subscription->update([
            'status' => SubscriptionStatus::Active, 'current_period_start' => $start, 'current_period_end' => $end,
            'grace_ends_at' => $this->graceAfter($end), 'ended_at' => null,
        ]);
    }

    /**
     * Moves the account to the plan of a scheduled change. The new subscription keeps the finished
     * period, so access runs on normal grace until its first charge is confirmed.
     */
    public function applyScheduled(BillingAccount $account, SubscriptionChange $change): Subscription
    {
        $previous = $account->currentSubscription;
        $next = $this->replace($account, [
            'plan_version_id' => $change->to_plan_version_id, 'plan_price_id' => $change->to_plan_price_id,
            'source' => $previous->source, 'trial_ends_at' => $previous->trial_ends_at,
            'status' => $previous->source === SubscriptionSource::Trial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
            'current_period_start' => $previous->current_period_start, 'current_period_end' => $previous->current_period_end,
            'grace_ends_at' => $previous->grace_ends_at,
            'provider_subscription_code' => $change->provider_subscription_code, 'provider_token' => $change->provider_token,
        ], keepChangeId: $change->id);
        $change->update(['status' => ChangeStatus::Applied, 'applied_at' => now()]);

        return $next;
    }

    public function graceAfter(CarbonInterface $end): CarbonInterface
    {
        return $end->copy()->addDays(config('billing.grace_days'));
    }

    private function replace(BillingAccount $account, array $attributes, ?int $keepChangeId = null): Subscription
    {
        $previous = $account->currentSubscription;
        if ($previous) {
            $previous->update(['status' => SubscriptionStatus::Replaced, 'ended_at' => $previous->ended_at ?? now(), 'provider_setup_required' => false]);
            $previous->changes()->whereIn('status', ChangeStatus::open())
                ->when($keepChangeId, fn ($query) => $query->whereKeyNot($keepChangeId))
                ->update(['status' => ChangeStatus::Cancelled, 'outcome' => 'Replaced by a newer subscription.']);
        }
        $subscription = Subscription::create(['restaurant_id' => $account->restaurant_id] + $attributes);
        $account->update(['current_subscription_id' => $subscription->id]);
        $account->setRelation('currentSubscription', $subscription);

        return $subscription;
    }
}
