<?php

namespace App\Billing\Subscriptions;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\CheckoutPurpose;
use App\Billing\Enums\CheckoutStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Provider\CheckoutRequest;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderTransaction;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/** Starts hosted checkouts and applies them once the provider confirms the exact payment we asked for. */
class CheckoutService
{
    public function __construct(
        private BillingProvider $provider,
        private QuoteService $quotes,
        private SubscriptionBook $book,
        private BillingAccounts $accounts,
        private RestaurantBillingLock $lock,
        private ProviderSync $sync,
    ) {}

    /** @param  int  $acceptedAmount  The amount the owner saw and agreed to. */
    public function start(int $restaurantId, User $owner, PlanPrice $price, int $acceptedAmount): BillingCheckout
    {
        if (!$price->isPayable()) {
            throw BillingRefusal::notPayable();
        }
        if (!$this->provider->isConfigured()) {
            throw ProviderException::notConfigured();
        }
        $this->accounts->ensure($restaurantId);

        return $this->lock->run($restaurantId, function () use ($restaurantId, $owner, $price, $acceptedAmount) {
            [$checkout, $isNew] = $this->book->write($restaurantId, fn (BillingAccount $account) => $this->prepare($account, $owner, $price, $acceptedAmount));
            if (!$isNew) {
                return $checkout;
            }

            try {
                $url = $this->provider->startCheckout(new CheckoutRequest(
                    $checkout->reference, $this->providerEmail($restaurantId), $checkout->amount, $checkout->currency,
                    url('/billing/checkout/'.$checkout->reference),
                    $checkout->purpose->usesProviderPlan() ? $price->provider_plan_code : null,
                ));
            } catch (ProviderException $exception) {
                $checkout->update(['status' => CheckoutStatus::Failed, 'outcome' => 'The payment page could not be opened.']);
                throw $exception;
            }
            $checkout->update(['authorization_url' => $url]);

            return $checkout;
        });
    }

    /** Safe to call any number of times, from the return page, a webhook, or reconciliation. */
    public function confirm(BillingCheckout $checkout): BillingCheckout
    {
        if ($checkout->status->isSettled()) {
            return $checkout;
        }

        return $this->lock->run($checkout->restaurant_id, function () use ($checkout) {
            $checkout->refresh();
            if ($checkout->status->isSettled()) {
                return $checkout;
            }

            // A superseded or expired checkout can still be paid from an old tab, so every open state is verified.
            $payment = $this->provider->transaction($checkout->reference);
            if (!$payment?->succeeded()) {
                $this->recordUnpaid($checkout, $payment);

                return $checkout;
            }

            $this->book->write($checkout->restaurant_id, function (BillingAccount $account) use ($checkout, $payment) {
                $problem = $this->mismatch($checkout, $payment, $account);
                $problem ? $this->holdForReview($account, $checkout, $payment, $problem) : $this->apply($account, $checkout, $payment);
            });
            // The payment is already applied. A provider hiccup here is retried by reconciliation.
            rescue(fn () => $this->sync->sync($checkout->restaurant_id));

            return $checkout->refresh();
        });
    }

    /** @return array{BillingCheckout, bool} */
    private function prepare(BillingAccount $account, User $owner, PlanPrice $price, int $acceptedAmount): array
    {
        $quote = $this->quotes->quote($account->restaurant_id, $price);
        if (!$quote->isImmediate()) {
            throw new BillingRefusal('This change takes effect at your next renewal, so there is nothing to pay now.', 'takes_effect_at_renewal');
        }
        if ($quote->amountDue !== $acceptedAmount) {
            throw new BillingRefusal('The amount due has changed. Review the new amount before you pay.', 'quote_changed', ['quote' => $quote->toArray()]);
        }

        $open = BillingCheckout::where('restaurant_id', $account->restaurant_id)->where('status', CheckoutStatus::Pending);
        $reusable = (clone $open)->where('plan_price_id', $price->id)->where('amount', $quote->amountDue)
            ->where('purpose', $quote->purpose)->where('base_subscription_id', $account->current_subscription_id)
            ->whereNotNull('authorization_url')->where('created_at', '>', now()->subMinutes(config('billing.checkout.reuse_minutes')))
            ->latest('id')->first();
        if ($reusable) {
            return [$reusable, false];
        }
        $open->update(['status' => CheckoutStatus::Superseded]);
        $this->reserveProviderEmail($account, $owner);

        return [BillingCheckout::create([
            'restaurant_id' => $account->restaurant_id, 'user_id' => $owner->id, 'plan_price_id' => $price->id,
            'base_subscription_id' => $account->current_subscription_id, 'purpose' => $quote->purpose,
            'reference' => 'sdb-'.Str::lower((string) Str::ulid()).'-'.Str::lower(Str::random(12)),
            'amount' => $quote->amountDue, 'currency' => $price->currency, 'status' => CheckoutStatus::Pending,
            'expires_at' => now()->addHours(config('billing.checkout.expire_hours')),
        ]), true];
    }

    /** Provider events name a customer, not a restaurant, so each restaurant needs its own customer. */
    private function reserveProviderEmail(BillingAccount $account, User $owner): void
    {
        if ($account->provider_email) {
            return;
        }
        $email = Str::lower($account->contact_email ?: $owner->email);
        if (BillingAccount::where('provider_email', $email)->exists()) {
            [$name, $domain] = explode('@', $email, 2);
            $email = "{$name}+restaurant{$account->restaurant_id}@{$domain}";
        }
        $account->update(['provider_email' => $email]);
    }

    private function providerEmail(int $restaurantId): string
    {
        return BillingAccount::where('restaurant_id', $restaurantId)->value('provider_email');
    }

    private function recordUnpaid(BillingCheckout $checkout, ?ProviderTransaction $payment): void
    {
        if ($checkout->status === CheckoutStatus::Pending && $checkout->expires_at->isPast()) {
            $checkout->update(['status' => CheckoutStatus::Expired, 'outcome' => 'The payment was not completed.']);
        } elseif ($checkout->status === CheckoutStatus::Pending && $payment?->status === 'failed') {
            $checkout->update(['outcome' => 'The last payment attempt was declined.']);
        }
    }

    private function mismatch(BillingCheckout $checkout, ProviderTransaction $payment, BillingAccount $account): ?string
    {
        $price = $checkout->price;

        return match (true) {
            $payment->reference !== $checkout->reference => 'The payment reference does not match.',
            $payment->amount !== $checkout->amount || $payment->currency !== $checkout->currency => 'The payment amount or currency does not match.',
            $checkout->purpose->usesProviderPlan() && $payment->planCode !== $price->provider_plan_code => 'The payment is for a different plan.',
            !$payment->customerCode => 'The payment has no customer.',
            $account->provider_customer_code && $account->provider_customer_code !== $payment->customerCode => 'The payment belongs to a different customer.',
            $account->current_subscription_id !== $checkout->base_subscription_id && !$this->boughtBeforeTrial($checkout, $account) => 'The subscription changed after this checkout started.',
            $checkout->purpose === CheckoutPurpose::Upgrade
                && $account->currentSubscription->current_period_start->gt($checkout->created_at) => 'The subscription renewed after this checkout started.',
            default => null,
        };
    }

    /** An owner may leave the payment page, start the trial, and then pay after all. The full price was charged, so the plan applies. */
    private function boughtBeforeTrial(BillingCheckout $checkout, BillingAccount $account): bool
    {
        return $checkout->base_subscription_id === null && $checkout->purpose === CheckoutPurpose::Subscribe
            && $account->currentSubscription?->source === SubscriptionSource::Trial;
    }

    private function apply(BillingAccount $account, BillingCheckout $checkout, ProviderTransaction $payment): void
    {
        $price = $checkout->price;
        $previous = $account->currentSubscription;
        [$start, $end] = $this->paidPeriod($checkout, $previous, $payment->paidAt ?? now());
        $account->update(['provider_customer_id' => $payment->customerId, 'provider_customer_code' => $payment->customerCode]);
        $subscription = $this->book->startPaid($account, $price, $start, $end, providerSetup: !$checkout->purpose->usesProviderPlan());
        $this->invoice($checkout, $payment, $subscription->id, $checkout->purpose === CheckoutPurpose::Upgrade ? 'Plan upgrade' : 'Subscription');
        if ($checkout->purpose === CheckoutPurpose::Upgrade) {
            SubscriptionChange::create([
                'restaurant_id' => $account->restaurant_id, 'subscription_id' => $previous->id, 'type' => ChangeType::Upgrade,
                'to_plan_version_id' => $price->plan_version_id, 'to_plan_price_id' => $price->id, 'checkout_id' => $checkout->id,
                'status' => ChangeStatus::Applied, 'effective_at' => now(), 'confirmed_at' => now(), 'applied_at' => now(),
                'requested_by' => $checkout->user_id,
            ]);
        }
        $checkout->update(['status' => CheckoutStatus::Completed, 'subscription_id' => $subscription->id, 'completed_at' => now(), 'outcome' => null]);
    }

    /** @return array{CarbonInterface, CarbonInterface} */
    private function paidPeriod(BillingCheckout $checkout, ?Subscription $previous, CarbonInterface $paidAt): array
    {
        $interval = $checkout->price->interval;
        if ($checkout->purpose === CheckoutPurpose::Upgrade && $previous->price->interval === $interval) {
            return [$previous->current_period_start, $previous->current_period_end];
        }
        // Paying during grace covers the missed period. Paying after access ended starts a new one.
        if ($checkout->purpose === CheckoutPurpose::Recover && $previous->grace_ends_at?->gt($paidAt)) {
            return [$previous->current_period_end, $interval->after($previous->current_period_end)];
        }

        return [$paidAt, $interval->after($paidAt)];
    }

    /** The money is recorded, and access is left alone until a person has looked at it. */
    private function holdForReview(BillingAccount $account, BillingCheckout $checkout, ProviderTransaction $payment, string $problem): void
    {
        if (!$account->provider_customer_code && $payment->customerCode
            && !BillingAccount::where('provider_customer_code', $payment->customerCode)->exists()) {
            $account->update(['provider_customer_id' => $payment->customerId, 'provider_customer_code' => $payment->customerCode]);
        }
        $this->invoice($checkout, $payment, null, 'Payment under review');
        $checkout->update(['status' => CheckoutStatus::Review, 'completed_at' => now(), 'outcome' => $problem]);
    }

    private function invoice(BillingCheckout $checkout, ProviderTransaction $payment, ?int $subscriptionId, string $description): void
    {
        BillingInvoice::firstOrCreate(['provider_reference' => $payment->reference], [
            'restaurant_id' => $checkout->restaurant_id, 'subscription_id' => $subscriptionId, 'plan_price_id' => $checkout->plan_price_id,
            'amount' => $payment->amount, 'currency' => $payment->currency, 'status' => BillingInvoice::PAID,
            'description' => $description, 'paid_at' => $payment->paidAt ?? now(),
        ]);
    }
}
