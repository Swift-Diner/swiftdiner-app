<?php

namespace App\Billing\Subscriptions;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderSubscription;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;

/** Changes that wait for the end of the paid period: moving to another plan, cancelling, and undoing either. */
class PlanChangeService
{
    public function __construct(
        private BillingProvider $provider,
        private QuoteService $quotes,
        private SubscriptionBook $book,
        private RestaurantBillingLock $lock,
    ) {}

    public function schedule(int $restaurantId, PlanPrice $price, ?int $actorId, ChangeType $type = ChangeType::PlanAtRenewal, ?string $reason = null): SubscriptionChange
    {
        if (!$price->isPayable()) {
            throw BillingRefusal::notPayable();
        }

        return $this->lock->run($restaurantId, function () use ($restaurantId, $price, $actorId, $type, $reason) {
            // A version migration was already approved by platform staff, so it does not wait for an upgrade payment.
            if ($type !== ChangeType::Migration && $this->quotes->quote($restaurantId, $price)->isImmediate()) {
                throw new BillingRefusal('This plan starts as soon as it is paid for. Continue to checkout instead.', 'payment_required');
            }
            $current = $this->renewingSubscription($restaurantId);
            if ($current->openChange()?->to_plan_price_id === $price->id) {
                return $current->openChange();
            }
            if (($open = $current->openChange()) && $open->type !== ChangeType::Cancellation) {
                $this->undo($open);
            }

            $change = $this->book->write($restaurantId, function (BillingAccount $account) use ($current, $price, $actorId, $type, $reason) {
                $this->assertCurrent($account, $current);

                return SubscriptionChange::create([
                    'restaurant_id' => $account->restaurant_id, 'subscription_id' => $current->id, 'type' => $type,
                    'to_plan_version_id' => $price->plan_version_id, 'to_plan_price_id' => $price->id, 'status' => ChangeStatus::Pending,
                    'effective_at' => $current->current_period_end, 'requested_by' => $actorId, 'reason' => $reason,
                ]);
            });

            return $this->confirmPlanChange($change);
        });
    }

    public function cancel(int $restaurantId, ?int $actorId, ?string $reason = null): SubscriptionChange
    {
        return $this->lock->run($restaurantId, function () use ($restaurantId, $actorId, $reason) {
            $current = $this->renewingSubscription($restaurantId);
            $open = $current->openChange();
            if ($open?->type === ChangeType::Cancellation) {
                return $open;
            }
            if ($open) {
                $this->stopReplacement($open);
            }

            $change = $this->book->write($restaurantId, function (BillingAccount $account) use ($current, $open, $actorId, $reason) {
                $this->assertCurrent($account, $current);
                $open?->update(['status' => ChangeStatus::Cancelled, 'outcome' => 'The subscription was cancelled.']);

                return SubscriptionChange::create([
                    'restaurant_id' => $account->restaurant_id, 'subscription_id' => $current->id, 'type' => ChangeType::Cancellation,
                    'status' => ChangeStatus::Pending, 'effective_at' => $current->current_period_end,
                    'requested_by' => $actorId, 'reason' => $reason,
                ]);
            });

            return $this->confirmCancellation($change);
        });
    }

    /** Undoes a scheduled cancellation or plan change before it takes effect. */
    public function resume(int $restaurantId): void
    {
        $this->lock->run($restaurantId, function () use ($restaurantId) {
            $open = $this->account($restaurantId)->currentSubscription?->openChange();
            if (!$open || $open->effective_at->isPast()) {
                throw new BillingRefusal('There is no scheduled change to undo.', 'nothing_scheduled');
            }
            $this->undo($open);
        });
    }

    /** Finishes a change that was saved but not confirmed, for example after a timeout. */
    public function finish(SubscriptionChange $change): void
    {
        $this->lock->run($change->restaurant_id, function () use ($change) {
            $change->refresh();
            if ($change->status === ChangeStatus::Pending && $change->type !== ChangeType::Cancellation
                && !$change->provider_subscription_code && $change->effective_at->isPast()) {
                $change->update(['status' => ChangeStatus::Failed, 'outcome' => 'The change was not confirmed before the renewal date.']);
            } elseif ($change->status === ChangeStatus::Pending) {
                $change->type === ChangeType::Cancellation ? $this->confirmCancellation($change) : $this->confirmPlanChange($change);
            }
        });
    }

    private function confirmPlanChange(SubscriptionChange $change): SubscriptionChange
    {
        $current = $change->subscription;
        $account = $this->account($change->restaurant_id);
        $existing = $this->provider->subscription($current->provider_subscription_code);

        if (!$change->provider_subscription_code) {
            // The new recurring payment is created before the old one stops. If this fails, nothing has changed.
            $created = $this->findReplacement($account, $change) ?? $this->createReplacement($account, $change, $existing);
            $change->update(['provider_subscription_code' => $created->code, 'provider_token' => $created->token]);
        }
        if ($existing->willCharge()) {
            $this->provider->stopSubscription($existing->code, $existing->token);
        }

        $this->book->write($change->restaurant_id, function () use ($change, $current) {
            $change->update(['status' => ChangeStatus::Scheduled, 'confirmed_at' => now()]);
            SubscriptionChange::where('subscription_id', $current->id)->whereKeyNot($change->id)->whereIn('status', ChangeStatus::open())
                ->update(['status' => ChangeStatus::Cancelled, 'outcome' => 'Replaced by a newer plan change.']);
            $current->update(['cancel_at_period_end' => false]);
        });

        return $change->refresh();
    }

    private function createReplacement(BillingAccount $account, SubscriptionChange $change, ProviderSubscription $existing): ProviderSubscription
    {
        try {
            return $this->provider->createSubscription($account->provider_customer_code, $change->toPrice->provider_plan_code,
                (string) $existing->authorizationCode, $change->effective_at);
        } catch (ProviderException $exception) {
            if (!$exception->temporary) {
                $change->update(['status' => ChangeStatus::Failed, 'outcome' => $exception->getMessage()]);
            }
            throw $exception;
        }
    }

    /** Finds a replacement whose creation succeeded although its answer was lost. */
    private function findReplacement(BillingAccount $account, SubscriptionChange $change): ?ProviderSubscription
    {
        return collect($this->provider->subscriptionsFor((int) $account->provider_customer_id))
            ->first(fn (ProviderSubscription $item) => $item->willCharge() && $item->planCode === $change->toPrice->provider_plan_code
                && $item->createdAt?->gte($change->created_at->copy()->subMinute()));
    }

    private function confirmCancellation(SubscriptionChange $change): SubscriptionChange
    {
        $current = $change->subscription;
        if ($current->provider_subscription_code) {
            $existing = $this->provider->subscription($current->provider_subscription_code);
            if ($existing->willCharge()) {
                $this->provider->stopSubscription($existing->code, $existing->token);
            }
        }
        $this->book->write($change->restaurant_id, function () use ($change, $current) {
            $change->update(['status' => ChangeStatus::Scheduled, 'confirmed_at' => now()]);
            $current->update(['cancel_at_period_end' => true, 'provider_setup_required' => false]);
        });

        return $change->refresh();
    }

    private function undo(SubscriptionChange $change): void
    {
        $current = $change->subscription;
        $this->stopReplacement($change);
        $existing = $this->provider->subscription($current->provider_subscription_code);
        if (!$existing->willCharge()) {
            $this->provider->resumeSubscription($existing->code, $existing->token);
            if (!$this->provider->subscription($existing->code)->willCharge()) {
                throw new ProviderException('Paystack did not turn renewal back on.', temporary: false);
            }
        }
        $this->book->write($change->restaurant_id, function () use ($change, $current) {
            $change->update(['status' => ChangeStatus::Cancelled, 'outcome' => 'Undone before it took effect.']);
            $current->update(['cancel_at_period_end' => false]);
        });
    }

    private function stopReplacement(SubscriptionChange $change): void
    {
        if ($change->provider_subscription_code) {
            $replacement = $this->provider->subscription($change->provider_subscription_code);
            if ($replacement->willCharge()) {
                $this->provider->stopSubscription($replacement->code, $replacement->token);
            }
        }
    }

    private function renewingSubscription(int $restaurantId): Subscription
    {
        $current = $this->account($restaurantId)->currentSubscription;
        if (!$current?->isPaid() || $current->ended_at) {
            throw new BillingRefusal('This restaurant has no recurring subscription to change.', 'no_subscription');
        }
        if (!$current->provider_subscription_code) {
            throw new BillingRefusal('Your last payment is still being set up. Try again in a few minutes.', 'setup_pending');
        }

        return $current;
    }

    private function assertCurrent(BillingAccount $account, Subscription $subscription): void
    {
        if ($account->current_subscription_id !== $subscription->id) {
            throw new BillingRefusal('The subscription changed. Reload the page and try again.');
        }
    }

    private function account(int $restaurantId): BillingAccount
    {
        return BillingAccount::with('currentSubscription.price')->where('restaurant_id', $restaurantId)->firstOrFail();
    }
}
