<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\AccessState;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\Feature;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\EntitlementOverride;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\RestaurantSuspension;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use Carbon\CarbonInterface;

/**
 * Works out a restaurant's access from recorded deadlines. It never relies on a scheduled job
 * having run, so a late job cannot extend or shorten access.
 */
class EntitlementResolver
{
    public function resolve(int $restaurantId): Entitlements
    {
        $account = BillingAccount::with('currentSubscription.planVersion.features', 'currentSubscription.planVersion.limits')
            ->where('restaurant_id', $restaurantId)->first();
        $suspension = RestaurantSuspension::where('restaurant_id', $restaurantId)->whereNull('lifted_at')->latest('id')->first();
        if (!$account) {
            return new Entitlements(AccessState::Unmanaged, enforced: false, suspension: $suspension);
        }

        $subscription = $account->currentSubscription;
        $change = $subscription?->openChange();
        [$state, $endsAt] = $this->state($subscription, $change);
        $plan = $this->effectivePlan($subscription, $change);
        [$features, $limits] = $this->allowances($restaurantId, $state, $plan);
        $features[Feature::OnlineDinerPayments->value] = ($features[Feature::OnlineDinerPayments->value] ?? false)
            && $account->online_payments_approved_at !== null;

        return new Entitlements($state, $account->isEnforced(), $plan, $subscription, $change, $endsAt, $suspension, $features, $limits);
    }

    /** @return array{AccessState, ?CarbonInterface} */
    private function state(?Subscription $subscription, ?SubscriptionChange $change): array
    {
        if (!$subscription || $subscription->status === SubscriptionStatus::Replaced) {
            return [AccessState::None, null];
        }
        if ($subscription->ended_at?->isPast()) {
            return [AccessState::Expired, $subscription->ended_at];
        }
        if ($subscription->source === SubscriptionSource::Trial) {
            return $subscription->trial_ends_at?->isFuture()
                ? [AccessState::Trialing, $subscription->trial_ends_at] : [AccessState::Expired, $subscription->trial_ends_at];
        }

        $end = $subscription->current_period_end;
        if ($end?->isFuture()) {
            return [AccessState::Active, $end];
        }
        // A cancelled or fixed-term subscription stops on its end date. Only a missed renewal gets grace.
        $renews = $subscription->source === SubscriptionSource::Paystack
            && (!$subscription->cancel_at_period_end || $change?->type === ChangeType::PlanAtRenewal);
        if (!$end || !$renews || !$subscription->grace_ends_at?->isFuture()) {
            return [AccessState::Expired, $renews ? $subscription->grace_ends_at : $end];
        }

        // The provider charges during the due date, so the first hours are not a failure yet.
        $charging = $subscription->status !== SubscriptionStatus::PastDue
            && $end->copy()->addHours(config('billing.renewal_buffer_hours'))->isFuture();

        return [$charging ? AccessState::Active : AccessState::Grace, $subscription->grace_ends_at];
    }

    private function effectivePlan(?Subscription $subscription, ?SubscriptionChange $change): ?PlanVersion
    {
        $due = $change && $change->status === ChangeStatus::Scheduled && $change->to_plan_version_id && $change->effective_at->isPast();

        return $due ? $change->toVersion()->with(['features', 'limits', 'plan'])->first() : $subscription?->planVersion?->loadMissing('plan');
    }

    /** @return array{array<string, bool>, array<string, int>} */
    private function allowances(int $restaurantId, AccessState $state, ?PlanVersion $plan): array
    {
        if (!$state->isOpen() || !$plan) {
            return [[], $plan?->limitMap() ?? []];
        }

        $features = $plan->featureMap();
        $limits = $plan->limitMap();
        foreach (EntitlementOverride::where('restaurant_id', $restaurantId)->inEffect()->orderBy('id')->get() as $override) {
            if ($override->kind === EntitlementOverride::FEATURE) {
                $features[$override->key] = $override->value > 0;
            } else {
                $limits[$override->key] = $override->value;
            }
        }

        return [$features, $limits];
    }
}
