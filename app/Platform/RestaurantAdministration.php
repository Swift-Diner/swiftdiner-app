<?php

namespace App\Platform;

use App\Billing\Entitlements\CapacityCounter;
use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\Enforcement;
use App\Billing\Enums\Limit;
use App\Billing\Enums\SubscriptionSource;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\EntitlementOverride;
use App\Models\Billing\RestaurantSuspension;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use App\Models\Billing\UsagePeriod;
use App\Models\Restaurant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestaurantAdministration
{
    public function __construct(
        private PlatformAudit $audit,
        private PlatformActor $actor,
        private EntitlementResolver $resolver,
        private CapacityCounter $capacity,
        private UsageMeter $usage,
    ) {}

    /** @param  array{search?: ?string, status?: ?string, plan?: ?string}  $filters */
    public function search(array $filters): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $query = $this->withOwner()
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($search) {
                foreach (['restaurants.name', 'restaurants.slug', 'owners.name', 'owners.email'] as $column) {
                    $match->orWhereLike($column, "%{$search}%");
                }
            }));
        if ($plan = $filters['plan'] ?? null) {
            $query->whereIn('restaurants.id', $this->current()->whereHas('planVersion.plan', fn ($plans) => $plans->where('code', $plan))->select('subscriptions.restaurant_id'));
        }
        if ($status = $filters['status'] ?? null) {
            $this->filterStatus($query, $status);
        }

        return $query->orderByDesc('restaurants.id')->paginate(20)->through(fn (Restaurant $restaurant) => $this->summary($restaurant));
    }

    /** @return list<array<string, mixed>> */
    public function newest(int $count): array
    {
        return $this->withOwner()->orderByDesc('restaurants.id')->limit($count)->get()
            ->map(fn (Restaurant $restaurant) => $this->summary($restaurant) + ['created_at' => $restaurant->created_at?->toIso8601String()])->all();
    }

    /** Current subscriptions in one lifecycle state, by date, in the same way that access is decided. */
    public function inState(AccessState $state): Builder
    {
        $paid = fn () => $this->current()->whereNull('subscriptions.ended_at');

        return match ($state) {
            AccessState::Trialing => $paid()->where('source', SubscriptionSource::Trial)->where('trial_ends_at', '>', now()),
            AccessState::Active => $paid()->where('source', '!=', SubscriptionSource::Trial)->where('current_period_end', '>', now()),
            AccessState::Grace => $paid()->where('source', SubscriptionSource::Paystack)->where('current_period_end', '<=', now())
                ->where('grace_ends_at', '>', now())->where('cancel_at_period_end', false),
            default => $this->current()->whereNotIn('subscriptions.id', $this->inState(AccessState::Trialing)->select('subscriptions.id'))
                ->whereNotIn('subscriptions.id', $this->inState(AccessState::Active)->select('subscriptions.id'))
                ->whereNotIn('subscriptions.id', $this->inState(AccessState::Grace)->select('subscriptions.id')),
        };
    }

    /** The subscription that decides access at each restaurant, whether or not it has ended. */
    public function current(): Builder
    {
        return Subscription::query()->whereIn('subscriptions.id', BillingAccount::whereNotNull('current_subscription_id')->select('current_subscription_id'));
    }

    public function details(Restaurant $restaurant): array
    {
        $entitlements = $this->resolver->resolve($restaurant->id);
        $account = BillingAccount::where('restaurant_id', $restaurant->id)->first();
        $used = $this->usage->used($restaurant->id);

        return $this->summary($restaurant->fresh()->setAttribute('owner_email', DB::table('users')->where('id', $restaurant->owner_id)->value('email'))) + [
            'owner_id' => $restaurant->owner_id, 'created_at' => $restaurant->created_at?->toIso8601String(), 'timezone' => $restaurant->timezone,
            'contact' => $account?->only(['contact_name', 'contact_email']),
            'contact_review_required' => $account?->contact_review_required_at !== null,
            'online_payments_approved' => $account?->online_payments_approved_at !== null,
            'suspension' => $entitlements->suspension?->only(['reason', 'support_contact', 'suspended_at']),
            'onboarding' => $this->onboarding($restaurant->id),
            'limits' => collect(CapacityCounter::LIMITS)->map(fn (Limit $limit) => [
                'key' => $limit->value, 'label' => $limit->label(), 'used' => $this->capacity->count($restaurant->id, $limit), 'allowed' => $entitlements->limit($limit),
            ])->push([
                'key' => Limit::MonthlyOrders->value, 'label' => Limit::MonthlyOrders->label(), 'used' => $used, 'allowed' => $entitlements->limit(Limit::MonthlyOrders),
            ])->all(),
            'orders_on_record' => $this->usage->ordersOnRecord($restaurant->id),
            'usage_history' => UsagePeriod::where('restaurant_id', $restaurant->id)->orderByDesc('period_start')->limit(12)->get()
                ->map(fn ($period) => ['period' => substr((string) $period->period_start, 0, 7), 'used' => $period->used])->all(),
            'subscription' => $this->subscription($entitlements->subscription),
            'change' => $this->change($entitlements->openChange),
            'history' => Subscription::where('restaurant_id', $restaurant->id)->with('planVersion.plan', 'price')->latest('id')->limit(20)->get()->map($this->subscription(...))->all(),
            'changes' => SubscriptionChange::where('restaurant_id', $restaurant->id)->with('toVersion.plan')->latest('id')->limit(20)->get()->map($this->change(...))->all(),
            'invoices' => BillingInvoice::where('restaurant_id', $restaurant->id)->latest('id')->limit(24)->get()
                ->map(fn ($invoice) => $invoice->only(['id', 'description', 'amount', 'refunded_amount', 'currency', 'status', 'provider_reference', 'paid_at']))->all(),
            'checkouts' => BillingCheckout::where('restaurant_id', $restaurant->id)->latest('id')->limit(10)->get()
                ->map(fn ($checkout) => $checkout->only(['id', 'reference', 'purpose', 'amount', 'currency', 'status', 'outcome', 'created_at']))->all(),
            'overrides' => EntitlementOverride::where('restaurant_id', $restaurant->id)->latest('id')->limit(20)->get()
                ->map(fn ($override) => $override->only(['id', 'kind', 'key', 'value', 'starts_at', 'expires_at', 'revoked_at', 'reason']))->all(),
            'events' => BillingEvent::where('restaurant_id', $restaurant->id)->latest('id')->limit(20)->get()
                ->map(fn ($event) => $event->only(['id', 'type', 'status', 'attempts', 'outcome', 'created_at']))->all(),
        ];
    }

    public function suspend(Restaurant $restaurant, string $reason, ?string $contact): void
    {
        $this->audit->change('restaurant.suspended', $restaurant, $restaurant->id, $reason, [], function () use ($restaurant, $reason, $contact) {
            // The same lock that orders take, so none is accepted after this commits.
            Restaurant::lockForUpdate()->findOrFail($restaurant->id);
            if ($this->openSuspension($restaurant->id)) {
                throw ValidationException::withMessages(['restaurant' => 'This restaurant is already suspended.']);
            }
            RestaurantSuspension::create([
                'restaurant_id' => $restaurant->id, 'reason' => $reason, 'support_contact' => $contact ?: config('billing.support_contact'),
                'suspended_by' => $this->actor->id(), 'suspended_at' => now(),
            ]);
        }, fn () => ['suspended' => true]);
    }

    public function restore(Restaurant $restaurant, string $reason): void
    {
        $this->audit->change('restaurant.restored', $restaurant, $restaurant->id, $reason, ['suspended' => true], function () use ($restaurant, $reason) {
            Restaurant::lockForUpdate()->findOrFail($restaurant->id);
            $suspension = $this->openSuspension($restaurant->id) ?? throw ValidationException::withMessages(['restaurant' => 'This restaurant is not suspended.']);
            $suspension->update(['lifted_by' => $this->actor->id(), 'lifted_at' => now(), 'lift_reason' => $reason]);
        }, fn () => ['suspended' => false]);
    }

    public function setEnforcement(Restaurant $restaurant, Enforcement $enforcement, string $reason): void
    {
        $account = BillingAccount::where('restaurant_id', $restaurant->id)->firstOrFail();
        $this->audit->change('restaurant.enforcement_changed', $restaurant, $restaurant->id, $reason, ['enforcement' => $account->enforcement->value],
            fn () => $account->update(['enforcement' => $enforcement]), fn () => ['enforcement' => $enforcement->value]);
    }

    public function approveOnlinePayments(Restaurant $restaurant, bool $approved, string $reason): void
    {
        $account = BillingAccount::where('restaurant_id', $restaurant->id)->firstOrFail();
        $this->audit->change('restaurant.online_payments_changed', $restaurant, $restaurant->id, $reason, ['approved' => $account->online_payments_approved_at !== null],
            fn () => $account->update(['online_payments_approved_at' => $approved ? now() : null]), fn () => ['approved' => $approved]);
    }

    private function openSuspension(int $restaurantId): ?RestaurantSuspension
    {
        return RestaurantSuspension::where('restaurant_id', $restaurantId)->whereNull('lifted_at')->latest('id')->first();
    }

    private function filterStatus(Builder $query, string $status): void
    {
        match ($status) {
            'suspended' => $query->whereIn('restaurants.id', RestaurantSuspension::whereNull('lifted_at')->select('restaurant_id')),
            'none' => $query->whereNotIn('restaurants.id', $this->current()->select('subscriptions.restaurant_id')),
            default => $query->whereIn('restaurants.id', $this->inState(AccessState::from($status))->select('subscriptions.restaurant_id')),
        };
    }

    private function withOwner(): Builder
    {
        return Restaurant::query()->select('restaurants.*')
            ->join('users as owners', 'owners.id', '=', 'restaurants.owner_id')->addSelect('owners.email as owner_email');
    }

    private function summary(Restaurant $restaurant): array
    {
        $entitlements = $this->resolver->resolve($restaurant->id);

        return [
            'id' => $restaurant->id, 'name' => $restaurant->name, 'slug' => $restaurant->slug, 'owner_email' => $restaurant->owner_email,
            'state' => $entitlements->state->value, 'plan' => $entitlements->plan?->plan->name, 'plan_code' => $entitlements->plan?->plan->code,
            'access_ends_at' => $entitlements->accessEndsAt?->toIso8601String(),
            'enforced' => $entitlements->enforced, 'suspended' => $entitlements->suspension !== null,
        ];
    }

    private function subscription(?Subscription $subscription): ?array
    {
        return $subscription ? [
            'id' => $subscription->id, 'plan' => $subscription->planVersion->plan->name, 'version' => $subscription->planVersion->version,
            'price' => $subscription->price?->summary(), 'source' => $subscription->source->value, 'status' => $subscription->status->value,
            'period_start' => $subscription->current_period_start?->toIso8601String(), 'period_end' => $subscription->current_period_end?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(), 'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'cancel_at_period_end' => $subscription->cancel_at_period_end, 'ended_at' => $subscription->ended_at?->toIso8601String(),
            'renewal_pending' => $subscription->provider_setup_required,
        ] : null;
    }

    private function change(?SubscriptionChange $change): ?array
    {
        return $change ? [
            'id' => $change->id, 'type' => $change->type->value, 'status' => $change->status->value, 'plan' => $change->toVersion?->plan->name,
            'effective_at' => $change->effective_at->toIso8601String(), 'reason' => $change->reason, 'outcome' => $change->outcome,
        ] : null;
    }

    private function onboarding(int $restaurantId): array
    {
        $exists = fn (string $table) => DB::table($table)->where('restaurant_id', $restaurantId)->exists();

        return ['branch' => $exists('branches'), 'menu' => $exists('items'), 'tables' => $exists('dining_tables'), 'first_order' => $exists('orders')];
    }
}
