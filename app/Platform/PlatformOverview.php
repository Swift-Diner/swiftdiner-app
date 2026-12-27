<?php

namespace App\Platform;

use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\CheckoutStatus;
use App\Billing\Enums\EventStatus;
use App\Billing\Enums\Limit;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\Plan;
use App\Models\Billing\RestaurantSuspension;
use App\Models\Billing\Subscription;
use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;

class PlatformOverview
{
    public function __construct(private RestaurantAdministration $restaurants, private BillingDirectory $billing, private UsageMeter $usage) {}

    public function build(): array
    {
        $paying = $this->restaurants->inState(AccessState::Active)->where('source', SubscriptionSource::Paystack);
        $oldest = BillingEvent::whereIn('status', [EventStatus::Received, EventStatus::Processing])->min('created_at');
        $started = BillingCheckout::where('created_at', '>', now()->subDays(30));

        return [
            'restaurants' => [
                'total' => Restaurant::count(),
                'with_access' => $this->restaurants->inState(AccessState::Active)->count() + $this->restaurants->inState(AccessState::Trialing)->count()
                    + $this->restaurants->inState(AccessState::Grace)->count(),
                'trialing' => $this->restaurants->inState(AccessState::Trialing)->count(),
                'trials_ending' => $this->billing->focused('trial_ending')->count(),
                'paying' => (clone $paying)->count(),
                'renewals_due' => $this->billing->focused('renewing')->count(),
                'failed_payments' => $this->restaurants->inState(AccessState::Grace)->where(fn ($late) => $late->where('status', SubscriptionStatus::PastDue)
                    ->orWhere('current_period_end', '<', now()->subHours(config('billing.renewal_buffer_hours'))))->count(),
                'cancellations' => $this->billing->focused('cancelling')->count(),
                'suspended' => RestaurantSuspension::whereNull('lifted_at')->count(),
                'report_only' => BillingAccount::where('enforcement', 'report')->count(),
                'without_account' => Restaurant::whereNotIn('id', BillingAccount::select('restaurant_id'))->count(),
            ],
            // SwiftDinner fees only. Restaurant sales never appear here.
            'recurring_revenue' => (clone $paying)->with('price')->get()->groupBy('price.currency')->map(fn ($subscriptions, $currency) => [
                'currency' => $currency, 'monthly_amount' => (int) round($subscriptions->sum(fn (Subscription $item) => $item->price->interval->monthlyAmount($item->price->amount))),
                'subscriptions' => $subscriptions->count(),
            ])->values()->all(),
            'plans' => $this->plans(),
            'newest' => $this->restaurants->newest(5),
            'health' => [
                'unresolved_events' => BillingEvent::whereIn('status', [EventStatus::Failed, EventStatus::Unmatched])->count(),
                'oldest_waiting_event_minutes' => $oldest ? (int) now()->parse($oldest)->diffInMinutes(now()) : 0,
                'payments_in_review' => BillingCheckout::where('status', CheckoutStatus::Review)->count(),
                'renewals_not_set_up' => $this->billing->focused('setup')->count(),
                'checkouts_started' => (clone $started)->count(),
                'checkouts_completed' => (clone $started)->where('status', CheckoutStatus::Completed)->count(),
                'usage_discrepancies' => $this->usageDiscrepancies(),
            ],
        ];
    }

    /**
     * Restaurants with access, by plan and by how they got it.
     *
     * @return list<array<string, int|string>>
     */
    private function plans(): array
    {
        $open = Subscription::query()->where(function ($any) {
            foreach ([AccessState::Trialing, AccessState::Active, AccessState::Grace] as $state) {
                $any->orWhereIn('subscriptions.id', $this->restaurants->inState($state)->select('subscriptions.id'));
            }
        })->with('planVersion')->get(['id', 'plan_version_id', 'source'])->groupBy('planVersion.plan_id');

        return Plan::orderBy('rank')->get()->map(function (Plan $plan) use ($open) {
            $sources = $open->get($plan->id, collect())->countBy(fn (Subscription $item) => $item->source->value);

            return ['code' => $plan->code, 'name' => $plan->name] + collect(SubscriptionSource::cases())
                ->mapWithKeys(fn (SubscriptionSource $source) => [$source->value => $sources->get($source->value, 0)])->all();
        })->all();
    }

    /** Restaurants with more orders this month than were counted. Deleted orders can only lower the first number. */
    private function usageDiscrepancies(): int
    {
        $zone = config('app.timezone');
        $orders = DB::table('orders')->whereNotNull('restaurant_id')
            ->where('created_at', '>=', $this->usage->periodStart()->setTimezone($zone)->format('Y-m-d H:i:s'))
            ->groupBy('restaurant_id')->select('restaurant_id', DB::raw('COUNT(*) as orders'));

        return DB::query()->fromSub($orders, 'placed')->leftJoin('usage_periods', fn ($join) => $join
            ->on('usage_periods.restaurant_id', '=', 'placed.restaurant_id')->where('metric', Limit::MonthlyOrders->value)
            ->where('period_start', $this->usage->periodStart()->toDateString()))
            ->whereRaw('placed.orders > COALESCE(usage_periods.used, 0)')->count();
    }
}
