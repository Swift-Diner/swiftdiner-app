<?php

namespace App\Billing;

use App\Billing\Entitlements\CapacityCounter;
use App\Billing\Entitlements\Entitlements;
use App\Billing\Entitlements\EntitlementService;
use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\CheckoutStatus;
use App\Billing\Enums\Feature;
use App\Billing\Enums\Interval;
use App\Billing\Enums\Limit;
use App\Billing\Subscriptions\BillingAccounts;
use App\Billing\Subscriptions\QuoteService;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\SubscriptionChange;
use App\Models\Restaurant;

/** Shapes billing data for the restaurant dashboard. */
class RestaurantBillingView
{
    public function __construct(
        private EntitlementService $entitlements,
        private CapacityCounter $capacity,
        private UsageMeter $usage,
        private QuoteService $quotes,
        private BillingAccounts $accounts,
    ) {}

    /** What every staff member may see: whether work can continue and how much room is left. */
    public function access(Restaurant $restaurant): array
    {
        $entitlements = $this->entitlements->for($restaurant->id);

        return [
            'restaurant_id' => $restaurant->id,
            'open' => !$entitlements->enforced || $entitlements->isOpen(),
            'accepts_orders' => $this->entitlements->acceptsOrders($restaurant->id),
            'suspended' => $entitlements->suspension !== null,
            'support_contact' => $entitlements->suspension?->support_contact,
            'features' => collect(Feature::cases())->map(fn (Feature $feature) => [
                'key' => $feature->value, 'label' => $feature->label(),
                'enabled' => !$entitlements->enforced || $entitlements->allows($feature),
            ])->all(),
            'usage' => $this->usage($restaurant->id, $entitlements),
        ];
    }

    /** Adds subscription, invoice, and contact details for the owner. */
    public function overview(Restaurant $restaurant): array
    {
        $entitlements = $this->entitlements->for($restaurant->id);
        $account = BillingAccount::where('restaurant_id', $restaurant->id)->first();
        $subscription = $entitlements->subscription;
        $change = $entitlements->openChange;
        $trial = $this->accounts->availableTrial($restaurant);
        $checkout = BillingCheckout::where('restaurant_id', $restaurant->id)->where('status', CheckoutStatus::Pending)
            ->where('expires_at', '>', now())->latest('id')->first();

        return $this->access($restaurant) + [
            'restaurant_name' => $restaurant->name,
            'state' => $entitlements->state->value,
            'enforced' => $entitlements->enforced,
            'access_ends_at' => $entitlements->accessEndsAt?->toIso8601String(),
            'plan' => $entitlements->plan ? [
                'code' => $entitlements->plan->plan->code, 'name' => $entitlements->plan->plan->name,
                'included_features' => $entitlements->plan->featureMap(),
            ] : null,
            'subscription' => $subscription ? [
                'source' => $subscription->source->value,
                'price' => $subscription->price?->summary(),
                'period_start' => $subscription->current_period_start?->toIso8601String(),
                'period_end' => $subscription->current_period_end?->toIso8601String(),
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'can_update_payment' => $subscription->isPaid() && $subscription->provider_subscription_code && !$subscription->ended_at,
                'renewal_being_set_up' => $subscription->isPaid() && !$subscription->cancel_at_period_end
                    && ($subscription->provider_setup_required || !$subscription->provider_subscription_code),
            ] : null,
            'trial_offer' => $trial ? ['plan_code' => $trial->plan->code, 'plan' => $trial->plan->name, 'days' => config('billing.trial.days')] : null,
            'change' => $change ? $this->change($change) : null,
            'pending_checkout' => $checkout ? [
                'reference' => $checkout->reference, 'price' => $checkout->price->summary(), 'plan' => $checkout->price->version->plan->name,
            ] : null,
            'contact' => $account ? [
                'name' => $account->contact_name, 'email' => $account->contact_email,
                'review_required' => $account->contact_review_required_at !== null,
            ] : null,
            'invoices' => BillingInvoice::where('restaurant_id', $restaurant->id)->with('price.version.plan')->latest('id')->limit(24)->get()
                ->map(fn (BillingInvoice $invoice) => $this->invoice($invoice))->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function plans(Restaurant $restaurant): array
    {
        $current = $this->entitlements->for($restaurant->id)->subscription;

        return Plan::whereNull('retired_at')->orderBy('rank')->get()->map(function (Plan $plan) use ($current) {
            $version = $plan->currentVersion()?->load(['features', 'limits', 'prices.version.plan']);
            $isCurrent = $current?->planVersion->plan_id === $plan->id;
            $prices = collect($version?->prices)
                // A subscriber on an earlier version still sees the price they pay.
                ->when($isCurrent && $current->price && $current->price->plan_version_id !== $version?->id, fn ($prices) => $prices->push($current->price))
                ->filter(fn (PlanPrice $price) => $this->quotes->isOffered($price, $current))
                ->sortBy(fn (PlanPrice $price) => [$price->currency, array_search($price->interval, Interval::cases(), true)]);

            return $version ? [
                'code' => $plan->code, 'name' => $plan->name, 'description' => $plan->description, 'is_current' => $isCurrent,
                'prices' => $prices->map(fn (PlanPrice $price) => $price->summary() + ['is_current' => $price->id === $current?->plan_price_id])->values()->all(),
                'features' => collect(Feature::cases())->map(fn (Feature $feature) => [
                    'key' => $feature->value, 'label' => $feature->label(), 'included' => $version->includes($feature),
                ])->all(),
                'limits' => collect(Limit::cases())->map(fn (Limit $limit) => [
                    'key' => $limit->value, 'label' => $limit->label(), 'value' => $version->allowance($limit),
                ])->all(),
            ] : null;
        })->filter()->values()->all();
    }

    public function quote(Restaurant $restaurant, PlanPrice $price): array
    {
        $quote = $this->quotes->quote($restaurant->id, $price);

        return $quote->toArray() + [
            'restaurant_name' => $restaurant->name,
            'plan' => $price->version->plan->name,
            'price' => $price->summary(),
            'payable' => $price->isPayable(),
        ] + $this->impact($restaurant->id, $price->version);
    }

    public function change(SubscriptionChange $change): array
    {
        return [
            'type' => $change->type === ChangeType::Cancellation ? 'cancellation' : 'plan',
            'confirmed' => $change->status === ChangeStatus::Scheduled,
            'plan' => $change->toVersion?->plan->name,
            'price' => $change->toPrice?->summary(),
            'effective_at' => $change->effective_at->toIso8601String(),
            'can_undo' => $change->effective_at->isFuture(),
        ];
    }

    /** Compares current use with the new plan, so an owner sees every effect before confirming. */
    public function impact(int $restaurantId, PlanVersion $version): array
    {
        $version->loadMissing(['features', 'limits']);
        $entitlements = $this->entitlements->for($restaurantId);
        // Online payments also wait for approval, but a plan that includes them already has them. Trials never do.
        $has = fn (Feature $feature) => $entitlements->allows($feature) || ($feature === Feature::OnlineDinerPayments
            && $entitlements->isOpen() && $entitlements->state !== AccessState::Trialing && $entitlements->plan?->includes($feature));

        return [
            'limits' => collect($this->usage($restaurantId, $entitlements))->map(function (array $row) use ($version) {
                $new = $version->allowance(Limit::from($row['key']));

                return $row + ['new_allowed' => $new, 'over' => max(0, $row['used'] - $new)];
            })->all(),
            'features_gained' => $this->featureLabels(fn (Feature $feature) => $version->includes($feature) && !$has($feature)),
            'features_lost' => $this->featureLabels(fn (Feature $feature) => !$version->includes($feature) && $has($feature)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function usage(int $restaurantId, Entitlements $entitlements): array
    {
        $counts = $this->capacity->counts($restaurantId) + [Limit::MonthlyOrders->value => $this->usage->used($restaurantId)];

        return collect(Limit::cases())->map(fn (Limit $limit) => [
            'key' => $limit->value, 'label' => $limit->label(), 'used' => $counts[$limit->value], 'allowed' => $entitlements->limit($limit),
            'resets_at' => $limit === Limit::MonthlyOrders ? $this->usage->resetsAt()->toIso8601String() : null,
        ])->all();
    }

    private function invoice(BillingInvoice $invoice): array
    {
        return [
            'id' => $invoice->id, 'description' => $invoice->description, 'plan' => $invoice->price?->version->plan->name,
            'amount' => $invoice->amount, 'refunded_amount' => $invoice->refunded_amount, 'currency' => $invoice->currency,
            'status' => $invoice->status, 'reference' => $invoice->provider_reference, 'paid_at' => $invoice->paid_at?->toIso8601String(),
        ];
    }

    /** @return list<string> */
    private function featureLabels(callable $matches): array
    {
        return collect(Feature::cases())->filter($matches)->map(fn (Feature $feature) => $feature->label())->values()->all();
    }
}
