<?php

namespace App\Billing\Subscriptions;

use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\CheckoutPurpose;
use App\Billing\Enums\Interval;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\Subscription;

/** Prices a move from the restaurant's current subscription to another published price. */
class QuoteService
{
    public function __construct(private EntitlementResolver $resolver) {}

    public function quote(int $restaurantId, PlanPrice $price): Quote
    {
        $price->loadMissing('version.plan');
        $entitlements = $this->resolver->resolve($restaurantId);
        $current = $entitlements->subscription;
        if (!$this->isOffered($price, $current)) {
            throw new BillingRefusal('This plan is not available to buy.', 'plan_unavailable');
        }
        if (!$current?->isPaid() || $entitlements->state !== AccessState::Active) {
            return $this->fullPrice($price, $current, $entitlements->state);
        }

        if ($current->plan_price_id === $price->id) {
            throw new BillingRefusal('This restaurant is already on this plan.', 'already_subscribed');
        }
        if ($current->current_period_end->isPast()) {
            throw new BillingRefusal('Your renewal is being processed. Try again once it is confirmed.', 'renewal_processing');
        }
        $from = $current->price;
        if ($from->currency !== $price->currency) {
            throw new BillingRefusal('Plans in another currency need help from support.', 'currency_change');
        }

        return ($this->isUpgrade($current, $price) ? $this->proratedUpgrade($current, $from, $price) : null)
            ?? new Quote($price, null, 0, 0, $current->current_period_end, $current->current_period_end);
    }

    public function isOffered(PlanPrice $price, ?Subscription $current = null): bool
    {
        if ($price->version->plan->retired_at) {
            return false;
        }

        // Subscribers keep their version, so the price they already have stays payable after a newer one is published.
        return $price->version->plan->currentVersion()?->id === $price->plan_version_id
            || ($current?->plan_price_id === $price->id && $price->version->isPublished());
    }

    private function fullPrice(PlanPrice $price, ?Subscription $current, AccessState $state): Quote
    {
        // A recurring subscription that still exists at the provider must be moved, not duplicated.
        $recovering = $current?->isPaid() && !$current->cancel_at_period_end;
        $start = $recovering && $state === AccessState::Grace ? $current->current_period_end : now();

        return new Quote($price, $recovering ? CheckoutPurpose::Recover : CheckoutPurpose::Subscribe,
            $price->amount, 0, now(), $price->interval->after($start));
    }

    private function isUpgrade(Subscription $current, PlanPrice $price): bool
    {
        $from = $current->planVersion->plan->rank;
        $to = $price->version->plan->rank;

        return $to > $from || ($to === $from && $current->price->interval === Interval::Monthly && $price->interval === Interval::Annually);
    }

    /**
     * Charges for whole days left in the period, so the amount an owner sees stays valid all day.
     * Returns null when the amount is too small to collect. The change then waits for renewal.
     */
    private function proratedUpgrade(Subscription $current, PlanPrice $from, PlanPrice $price): ?Quote
    {
        $total = max(1, (int) ceil($current->current_period_start->diffInDays($current->current_period_end)));
        $left = min($total, max(0, (int) ceil(now()->diffInDays($current->current_period_end))));
        $credit = intdiv($from->amount * $left, $total);

        if ($from->interval === $price->interval) {
            $due = intdiv($price->amount * $left, $total) - $credit;
            $renewsAt = $current->current_period_end;
        } else {
            $due = $price->amount - $credit;
            $renewsAt = $price->interval->after(now());
        }

        return $due >= max(1, config('billing.minimum_charge'))
            ? new Quote($price, CheckoutPurpose::Upgrade, $due, $credit, now(), $renewsAt) : null;
    }
}
