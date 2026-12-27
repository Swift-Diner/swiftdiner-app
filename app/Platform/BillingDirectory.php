<?php

namespace App\Platform;

use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\SubscriptionSource;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\Subscription;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Lists subscriptions, payments, and checkouts across every restaurant. It only reads. */
class BillingDirectory
{
    /** Groups that staff follow up on. The overview counts them and the subscription list shows them. */
    public const FOCUS = ['trial_ending', 'renewing', 'cancelling', 'setup'];

    public function __construct(private RestaurantAdministration $restaurants, private EntitlementResolver $resolver) {}

    public function focused(string $focus): Builder
    {
        return match ($focus) {
            'trial_ending' => $this->restaurants->inState(AccessState::Trialing)->where('trial_ends_at', '<=', now()->addDays(7)),
            'renewing' => $this->restaurants->inState(AccessState::Active)->where('source', SubscriptionSource::Paystack)
                ->where('current_period_end', '<=', now()->addDays(7))->where('cancel_at_period_end', false),
            'cancelling' => Subscription::query()->whereHas('changes', fn ($changes) => $changes
                ->where('type', ChangeType::Cancellation)->where('status', ChangeStatus::Scheduled)),
            'setup' => Subscription::query()->where('provider_setup_required', true)->whereNull('ended_at'),
        };
    }

    /** @param  array{search?: ?string, status?: ?string, plan?: ?string, source?: ?string, focus?: ?string}  $filters */
    public function subscriptions(array $filters): LengthAwarePaginator
    {
        $base = ($filters['focus'] ?? null) ? $this->focused($filters['focus']) : $this->restaurants->current();
        $query = Subscription::query()->whereIn('subscriptions.id', $base->select('subscriptions.id'))
            ->when($filters['status'] ?? null, fn ($rows, $status) => $rows
                ->whereIn('subscriptions.id', $this->restaurants->inState(AccessState::from($status))->select('subscriptions.id')))
            ->when($filters['source'] ?? null, fn ($rows, $source) => $rows->where('source', $source))
            ->when($filters['plan'] ?? null, fn ($rows, $plan) => $rows->whereHas('planVersion.plan', fn ($plans) => $plans->where('code', $plan)));
        $this->matching($query, $filters['search'] ?? null);

        return $query->with(['restaurant:id,name', 'planVersion.plan', 'price'])->orderByDesc('subscriptions.id')->paginate(20)
            ->through(fn (Subscription $subscription) => $this->subscription($subscription));
    }

    /** @param  array{search?: ?string, status?: ?string, from?: ?string, to?: ?string}  $filters */
    public function invoices(array $filters): LengthAwarePaginator
    {
        $query = BillingInvoice::query()
            ->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('status', $status))
            ->when($filters['from'] ?? null, fn ($rows, $date) => $rows->whereDate('paid_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($rows, $date) => $rows->whereDate('paid_at', '<=', $date));
        $this->matching($query, $filters['search'] ?? null, 'provider_reference');

        return $query->with('restaurant:id,name')->orderByDesc('id')->paginate(25)->through(fn (BillingInvoice $invoice) => [
            'restaurant' => $invoice->restaurant->name, 'paid_at' => $invoice->paid_at?->toIso8601String(),
        ] + $invoice->only(['id', 'restaurant_id', 'description', 'amount', 'refunded_amount', 'currency', 'status', 'provider_reference']));
    }

    /** @param  array{search?: ?string, status?: ?string}  $filters */
    public function checkouts(array $filters): LengthAwarePaginator
    {
        $query = BillingCheckout::query()->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('status', $status));
        $this->matching($query, $filters['search'] ?? null, 'reference');

        return $query->with('restaurant:id,name', 'price.version.plan')->orderByDesc('id')->paginate(25)->through(fn (BillingCheckout $checkout) => [
            'restaurant' => $checkout->restaurant->name, 'plan' => $checkout->price?->version->plan->name, 'created_at' => $checkout->created_at->toIso8601String(),
        ] + $checkout->only(['id', 'restaurant_id', 'purpose', 'amount', 'currency', 'status', 'outcome', 'reference']));
    }

    /** Finds rows by restaurant name or address, or by the start of a payment reference. */
    private function matching(Builder $query, ?string $search, ?string $reference = null): void
    {
        $search = trim((string) $search);
        if ($search === '') {
            return;
        }
        $query->where(fn ($match) => $match
            ->whereHas('restaurant', fn ($restaurants) => $restaurants->whereLike('name', "%{$search}%")->orWhereLike('slug', "%{$search}%"))
            ->when($reference, fn ($rows) => $rows->orWhereLike($reference, "{$search}%")));
    }

    private function subscription(Subscription $subscription): array
    {
        $access = $this->resolver->resolve($subscription->restaurant_id);
        $change = $access->openChange;

        return [
            'id' => $subscription->id, 'restaurant_id' => $subscription->restaurant_id, 'restaurant' => $subscription->restaurant->name,
            'plan' => $subscription->planVersion->plan->name, 'version' => $subscription->planVersion->version,
            'price' => $subscription->price?->summary(), 'source' => $subscription->source->value,
            'state' => $access->state->value, 'suspended' => $access->suspension !== null, 'access_ends_at' => $access->accessEndsAt?->toIso8601String(),
            'change' => $change ? ['type' => $change->type->value, 'plan' => $change->toVersion?->plan->name] : null,
            'renewal_pending' => $subscription->provider_setup_required && !$subscription->ended_at,
        ];
    }
}
