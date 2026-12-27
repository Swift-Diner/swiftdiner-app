<?php

namespace App\Billing\Notices;

use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\EventStatus;
use App\Billing\Enums\Limit;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Reconciliation\BillingReconciler;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\Subscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Reminders about trials, failed renewals, and paused access. Safe to run as often as needed. */
class LifecycleNotices
{
    public function __construct(
        private EntitlementResolver $resolver,
        private BillingNotifier $notifier,
        private UsageNotices $usageNotices,
        private UsageMeter $usage,
    ) {}

    public function run(): int
    {
        $sent = 0;
        BillingAccount::with('restaurant')->whereNotNull('current_subscription_id')->chunkById(200, function ($accounts) use (&$sent) {
            foreach ($accounts as $account) {
                $sent += rescue(fn () => $this->remind($account), 0);
            }
        });
        $this->alertStaff();

        return $sent;
    }

    private function remind(BillingAccount $account): int
    {
        $entitlements = $this->resolver->resolve($account->restaurant_id);
        $subscription = $entitlements->subscription;
        $name = $account->restaurant->name;
        if ($entitlements->isOpen()) {
            // Repeats a threshold message whose first delivery failed.
            $this->usageNotices->orderUsage($account->restaurant_id, $this->usage->used($account->restaurant_id),
                $entitlements->limit(Limit::MonthlyOrders), $this->usage->periodStart());
        }
        $send = fn (string $event, string $period, string $subject, array $lines, string $action) => (int) $this->notifier
            ->once($account->restaurant_id, $event, $period, $subject, $lines, $action);
        $ends = $entitlements->accessEndsAt?->copy()->utc()->format('j F Y, H:i').' UTC';
        $period = $subscription->id.':'.$subscription->current_period_end?->format('Y-m-d');

        if ($entitlements->state === AccessState::Trialing) {
            $days = now()->diffInDays($entitlements->accessEndsAt);

            return $days <= 1 ? $send('trial_ends_tomorrow', $period, "The trial for {$name} is about to end",
                ["The trial ends on {$ends}.", 'Choose a plan to keep taking new orders without a break.'], 'Choose a plan')
                : ($days <= 3 ? $send('trial_ending', $period, "The trial for {$name} ends in 3 days",
                    ["The trial ends on {$ends}.", 'Choose a plan at any time. Your menu, tables, and orders stay as they are.'], 'Choose a plan') : 0);
        }
        if ($entitlements->state === AccessState::Grace) {
            return $send('renewal_failed', $period, "We could not renew the plan for {$name}",
                ["Everything keeps working until {$ends}.", 'Pay now with any card to keep your plan.'], 'Fix payment');
        }
        // Old expiries are not news, for example when reminders are switched on for the first time.
        if ($entitlements->state === AccessState::Expired && $entitlements->accessEndsAt?->gt(now()->subDays(3))) {
            return $send('access_paused', $period, "New orders are paused at {$name}",
                [
                    $subscription->source === SubscriptionSource::Trial ? 'The trial has ended.' : 'The plan has ended.',
                    'Staff can still finish existing orders, and your menu and records are safe. Choose a plan to take new orders again.',
                ], 'Choose a plan');
        }

        return 0;
    }

    private function alertStaff(): void
    {
        $email = config('billing.alert_email');
        $stuck = BillingEvent::whereIn('status', [EventStatus::Failed, EventStatus::Unmatched])
            ->where('attempts', '>=', BillingReconciler::MAX_EVENT_ATTEMPTS)->where('updated_at', '>', now()->subDay())->count();
        $unmoved = Subscription::where('provider_setup_required', true)->whereNull('ended_at')->where('created_at', '<', now()->subHours(6))->count();
        if (!$email || (!$stuck && !$unmoved) || !Cache::add('billing:staff-alert:'.now()->format('Y-m-d'), true, now()->addDay())) {
            return;
        }
        rescue(fn () => Notification::route('mail', $email)->notify(new BillingNotice('Subscription billing needs attention', [
            "{$stuck} payment events could not be processed.", "{$unmoved} subscriptions have no working renewal yet.",
        ], 'Open platform billing', url('/platform/events'))));
    }
}
