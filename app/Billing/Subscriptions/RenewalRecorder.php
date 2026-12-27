<?php

namespace App\Billing\Subscriptions;

use App\Billing\Enums\ChangeStatus;
use App\Billing\Provider\ProviderTransaction;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\PlanPrice;

/** Records a confirmed recurring charge once and extends the paid period it covers. */
class RenewalRecorder
{
    /** A charge this many days before the period ends still counts as its renewal. */
    private const EARLY_DAYS = 5;

    public function __construct(private SubscriptionBook $book) {}

    /** Returns a problem to review, or null when the charge was recorded. */
    public function record(int $restaurantId, ProviderTransaction $payment): ?string
    {
        return $this->book->write($restaurantId, function (BillingAccount $account) use ($payment) {
            if (BillingInvoice::where('provider_reference', $payment->reference)->exists()) {
                return null;
            }
            $subscription = $account->currentSubscription;
            $change = $subscription?->openChange();
            if ($change?->status === ChangeStatus::Scheduled && $change->toPrice && $change->toPrice->provider_plan_code === $payment->planCode) {
                $subscription = $this->book->applyScheduled($account, $change);
            }

            $price = $subscription?->price;
            $matches = $price && $price->provider_plan_code === $payment->planCode;
            $problem = match (true) {
                !$matches => 'The charge is not for the current plan.',
                $price->amount !== $payment->amount || $price->currency !== $payment->currency => 'The charge does not match the plan price.',
                default => null,
            };

            $paidAt = $payment->paidAt ?? now();
            BillingInvoice::create([
                'restaurant_id' => $account->restaurant_id, 'subscription_id' => $matches ? $subscription->id : null,
                'plan_price_id' => $matches ? $price->id : PlanPrice::where('provider_plan_code', $payment->planCode)->value('id'),
                'provider_reference' => $payment->reference, 'amount' => $payment->amount, 'currency' => $payment->currency,
                'status' => BillingInvoice::PAID, 'description' => $problem ? 'Payment under review' : 'Renewal', 'paid_at' => $paidAt,
            ]);
            if ($problem) {
                return $problem;
            }

            $end = $subscription->current_period_end;
            if ($paidAt->gte($end->copy()->subDays(self::EARLY_DAYS))) {
                // A charge long after access ended pays for a new period, not for the time without access.
                $start = $subscription->grace_ends_at?->lt($paidAt) ? $paidAt : $end;
                $this->book->renew($subscription, $start, $price->interval->after($start));
            }

            return null;
        });
    }
}
