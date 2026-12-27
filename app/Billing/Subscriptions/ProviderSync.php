<?php

namespace App\Billing\Subscriptions;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderSubscription;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use Illuminate\Support\Facades\Log;

/**
 * Brings a restaurant's subscription in line with what the provider reports now. Events only say
 * that something happened, so late, repeated, or out-of-order events all end in the same state.
 */
class ProviderSync
{
    public function __construct(
        private BillingProvider $provider,
        private SubscriptionBook $book,
        private RestaurantBillingLock $lock,
    ) {}

    public function sync(int $restaurantId): void
    {
        $this->lock->run($restaurantId, function () use ($restaurantId) {
            $this->applyDueChange($restaurantId);
            $account = $this->account($restaurantId);
            $current = $account->currentSubscription;
            if (!$account->provider_customer_id) {
                return;
            }

            $remote = $this->provider->subscriptionsFor($account->provider_customer_id);
            if ($current?->isPaid() && $current->provider_setup_required) {
                $this->moveRecurringPayment($account, $current, $remote);
            } elseif ($current?->isPaid()) {
                $this->follow($account, $current, $remote);
                $this->stopOthers($account, $remote);
            }
            $account->update(['provider_synced_at' => now()]);
        });
    }

    /** Uses only local records, so it also works while the provider is unavailable. */
    public function applyDueChange(int $restaurantId): bool
    {
        return $this->book->write($restaurantId, function (BillingAccount $account) {
            $change = $account->currentSubscription?->openChange();
            if (!$change || $change->status !== ChangeStatus::Scheduled || $change->effective_at->isFuture()) {
                return false;
            }
            if ($change->type === ChangeType::Cancellation) {
                $change->update(['status' => ChangeStatus::Applied, 'applied_at' => now()]);
                $account->currentSubscription->update(['status' => SubscriptionStatus::Expired, 'ended_at' => $change->effective_at]);
            } else {
                $this->book->applyScheduled($account, $change);
            }

            return true;
        });
    }

    /**
     * After an upgrade or recovery payment, replaces the old recurring payment with one that starts
     * when the paid period ends. The old one stops first, so two can never charge together.
     *
     * @param  list<ProviderSubscription>  $remote
     */
    private function moveRecurringPayment(BillingAccount $account, Subscription $current, array $remote): void
    {
        $planCode = $current->price->provider_plan_code;
        $linked = $this->linkedCodes($account->restaurant_id);
        // An earlier attempt may have created it before the answer reached us.
        $created = collect($remote)->first(fn (ProviderSubscription $item) => $item->willCharge() && $item->planCode === $planCode
            && !in_array($item->code, $linked, true) && $item->nextPaymentAt?->gt(now()) && $item->createdAt?->gte($current->created_at->copy()->subMinute()));

        $this->stopOthers($account, $remote, $created?->code);
        if (!$created) {
            $checkout = BillingCheckout::where('subscription_id', $current->id)->latest('id')->firstOrFail();
            $payment = $this->provider->transaction($checkout->reference);
            if (!$payment?->authorizationCode || !$payment->reusable) {
                throw new ProviderException('The payment method cannot be charged again for renewals.', temporary: false);
            }
            $startsAt = $current->current_period_end->isFuture() ? $current->current_period_end : now()->addMinutes(5);
            $created = $this->provider->createSubscription($account->provider_customer_code, $planCode, $payment->authorizationCode, $startsAt);
        }
        $this->link($account->restaurant_id, $current->id, $created);
    }

    /** @param  list<ProviderSubscription>  $remote */
    private function follow(BillingAccount $account, Subscription $current, array $remote): void
    {
        if (!$current->provider_subscription_code) {
            $linked = $this->linkedCodes($account->restaurant_id);
            $match = collect($remote)->sortByDesc('createdAt')->first(fn (ProviderSubscription $item) => $item->planCode === $current->price->provider_plan_code
                && !in_array($item->code, $linked, true) && $item->willCharge());
            if (!$match) {
                return;
            }
            $this->link($account->restaurant_id, $current->id, $match);
        }

        $state = $this->provider->subscription($current->refresh()->provider_subscription_code);
        if ($state->planCode !== $current->price->provider_plan_code) {
            Log::warning('The provider subscription is on an unexpected plan.', ['subscription_id' => $current->id]);

            return;
        }
        $this->book->write($account->restaurant_id, function (BillingAccount $account) use ($current, $state) {
            if ($account->current_subscription_id === $current->id) {
                $this->apply($account->currentSubscription, $state);
            }
        });
    }

    private function apply(Subscription $subscription, ProviderSubscription $state): void
    {
        $end = $subscription->current_period_end;
        $next = $state->nextPaymentAt;
        $change = $subscription->openChange();
        if ($state->token !== '') {
            $subscription->update(['provider_token' => $state->token]);
        }

        if ($state->lastChargeFailed()) {
            if ($end->isPast()) {
                $subscription->update(['status' => SubscriptionStatus::PastDue]);
            }
        } elseif ($state->willCharge() && $next?->isFuture()) {
            if ($end->isPast() && $next->gt($end->copy()->addDays(4)) && $state->lastInvoicePaid) {
                // The latest charge succeeded and the next one is a period away, so this period is paid.
                $this->book->renew($subscription, $end, $next);
            } elseif (!$change && abs($end->diffInDays($next)) <= 4) {
                // Month-end subscriptions are charged on the 28th. Follow the provider's date.
                $this->book->renew($subscription, $subscription->current_period_start, $next);
            }
        }

        if ($state->willCharge() && $change?->type === ChangeType::Cancellation && $change->status === ChangeStatus::Scheduled) {
            $change->update(['status' => ChangeStatus::Cancelled, 'outcome' => 'Renewal was turned back on with the payment provider.']);
            $subscription->update(['cancel_at_period_end' => false]);
        } elseif (!$state->willCharge() && !$change && !$subscription->cancel_at_period_end) {
            $subscription->update(['cancel_at_period_end' => true]);
            SubscriptionChange::create([
                'restaurant_id' => $subscription->restaurant_id, 'subscription_id' => $subscription->id, 'type' => ChangeType::Cancellation,
                'status' => ChangeStatus::Scheduled, 'effective_at' => $subscription->current_period_end, 'confirmed_at' => now(),
                'reason' => 'Cancelled with the payment provider.',
            ]);
        }
    }

    /**
     * Stops every other SwiftDinner subscription this customer still has, such as a duplicate purchase.
     *
     * @param  list<ProviderSubscription>  $remote
     */
    private function stopOthers(BillingAccount $account, array $remote, ?string $keep = null): void
    {
        $change = $account->currentSubscription->openChange();
        $wanted = array_filter([$keep, $account->currentSubscription->refresh()->provider_subscription_code, $change?->provider_subscription_code]);
        $catalogue = PlanPrice::whereIn('provider_plan_code', array_filter(array_column($remote, 'planCode')))->pluck('provider_plan_code')->all();
        foreach ($remote as $item) {
            if ($item->willCharge() && !in_array($item->code, $wanted, true) && in_array($item->planCode, $catalogue, true)) {
                $this->provider->stopSubscription($item->code, $item->token);
            }
        }
    }

    private function link(int $restaurantId, int $subscriptionId, ProviderSubscription $remote): void
    {
        $this->book->write($restaurantId, fn () => Subscription::whereKey($subscriptionId)->firstOrFail()->update([
            'provider_subscription_code' => $remote->code, 'provider_token' => $remote->token, 'provider_setup_required' => false,
        ]));
    }

    /** @return list<string> */
    private function linkedCodes(int $restaurantId): array
    {
        return Subscription::where('restaurant_id', $restaurantId)->whereNotNull('provider_subscription_code')->pluck('provider_subscription_code')
            ->merge(SubscriptionChange::where('restaurant_id', $restaurantId)->whereNotNull('provider_subscription_code')->pluck('provider_subscription_code'))->all();
    }

    private function account(int $restaurantId): BillingAccount
    {
        return BillingAccount::with('currentSubscription.price')->where('restaurant_id', $restaurantId)->firstOrFail();
    }
}
