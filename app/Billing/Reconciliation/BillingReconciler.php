<?php

namespace App\Billing\Reconciliation;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\CheckoutStatus;
use App\Billing\Enums\EventStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Events\EventProcessor;
use App\Billing\Subscriptions\CheckoutService;
use App\Billing\Subscriptions\PlanChangeService;
use App\Billing\Subscriptions\ProviderSync;
use App\Billing\Subscriptions\RefundService;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingRefund;
use App\Models\Billing\OrderSubmission;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/** Repairs anything a missed webhook, timeout, or stopped worker left unfinished. */
class BillingReconciler
{
    public const MAX_EVENT_ATTEMPTS = 8;

    private const BATCH = 100;

    private int $failures = 0;

    public function __construct(
        private BillingProvider $provider,
        private EventProcessor $events,
        private CheckoutService $checkouts,
        private PlanChangeService $changes,
        private ProviderSync $sync,
        private RefundService $refunds,
    ) {}

    /** @return array<string, int> */
    public function run(): array
    {
        $this->failures = 0;
        $done = [
            'changes_applied' => $this->each($this->dueChanges(), fn (SubscriptionChange $change) => $this->sync->applyDueChange($change->restaurant_id)),
            'subscriptions_expired' => $this->recordExpired(),
        ];
        if ($this->provider->isConfigured()) {
            $done += [
                'events' => $this->each($this->unfinishedEvents(), fn (BillingEvent $event) => $this->events->process($event->id)),
                'checkouts' => $this->each($this->openCheckouts(), fn (BillingCheckout $checkout) => $this->checkouts->confirm($checkout)),
                'changes_confirmed' => $this->each(SubscriptionChange::where('status', ChangeStatus::Pending)->where('created_at', '<', now()->subMinutes(5)),
                    fn (SubscriptionChange $change) => $this->changes->finish($change)),
                'subscriptions_synced' => $this->each($this->staleAccounts(), fn (BillingAccount $account) => $this->sync->sync($account->restaurant_id)),
                'refunds' => $this->each(BillingInvoice::whereNotNull('provider_reference')->whereHas('refunds', fn ($refunds) => $refunds
                    ->whereNotIn('status', [BillingRefund::PROCESSED, BillingRefund::FAILED])->where('updated_at', '<', now()->subMinutes(30))),
                    fn (BillingInvoice $invoice) => $this->refunds->sync($invoice)),
            ];
        }
        OrderSubmission::where('created_at', '<', now()->subDays(30))->limit(5000)->delete();

        return $done + ['failures' => $this->failures];
    }

    private function dueChanges(): Builder
    {
        return SubscriptionChange::where('status', ChangeStatus::Scheduled)->where('effective_at', '<=', now());
    }

    private function unfinishedEvents(): Builder
    {
        return BillingEvent::where(fn ($query) => $query
            ->where(fn ($new) => $new->where('status', EventStatus::Received)->where('created_at', '<', now()->subMinutes(2)))
            ->orWhere(fn ($failed) => $failed->whereIn('status', [EventStatus::Failed, EventStatus::Unmatched])
                ->where('attempts', '<', self::MAX_EVENT_ATTEMPTS)->where('updated_at', '<', now()->subMinutes(10)))
            ->orWhere(fn ($stuck) => $stuck->where('status', EventStatus::Processing)->where('processing_at', '<', now()->subMinutes(10))));
    }

    private function openCheckouts(): Builder
    {
        return BillingCheckout::whereIn('status', [CheckoutStatus::Pending, CheckoutStatus::Superseded])
            ->where('created_at', '<', now()->subMinutes(5))->where('created_at', '>', now()->subDays(7));
    }

    /** Unfinished moves and overdue renewals are checked on every run, everything else once a day. */
    private function staleAccounts(): Builder
    {
        return BillingAccount::whereNotNull('provider_customer_id')->whereHas('currentSubscription', fn ($current) => $current
            ->where('source', SubscriptionSource::Paystack)->whereNull('ended_at'))
            ->where(fn ($query) => $query->whereNull('provider_synced_at')->orWhere('provider_synced_at', '<', now()->subDay())
                ->orWhereHas('currentSubscription', fn ($current) => $current->where('provider_setup_required', true)
                    ->orWhereNull('provider_subscription_code')
                    ->orWhere(fn ($overdue) => $overdue->where('current_period_end', '<', now())->where('grace_ends_at', '>', now()))))
            ->orderBy('provider_synced_at');
    }

    /** Keeps the stored status readable. Access itself is decided from the dates. */
    private function recordExpired(): int
    {
        $live = fn () => Subscription::whereNull('ended_at')->where('status', '!=', SubscriptionStatus::Replaced);

        return (clone $live())->where('source', SubscriptionSource::Trial)->where('trial_ends_at', '<=', now())
            ->where('status', '!=', SubscriptionStatus::Expired)->update(['status' => SubscriptionStatus::Expired])
            + (clone $live())->where('source', SubscriptionSource::Platform)->where('current_period_end', '<=', now())
                ->where('status', '!=', SubscriptionStatus::Expired)->update(['status' => SubscriptionStatus::Expired])
            + (clone $live())->where('source', SubscriptionSource::Paystack)->where('grace_ends_at', '<=', now())
                ->whereDoesntHave('changes', fn ($changes) => $changes->where('status', ChangeStatus::Scheduled)->where('type', '!=', ChangeType::Cancellation))
                ->where('status', '!=', SubscriptionStatus::Expired)->update(['status' => SubscriptionStatus::Expired]);
    }

    private function each(Builder $query, Closure $work): int
    {
        $count = 0;
        foreach ($query->limit(self::BATCH)->get() as $record) {
            try {
                $work($record);
                $count++;
            } catch (Throwable $exception) {
                // One restaurant's problem must not stop the others.
                $this->failures++;
                report($exception);
            }
        }

        return $count;
    }
}
