<?php

namespace App\Platform;

use App\Billing\Entitlements\UsageMeter;
use App\Billing\Enums\AccessState;
use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Enums\EventStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Entitlements\EntitlementResolver;
use App\Billing\Events\EventProcessor;
use App\Billing\Subscriptions\PlanChangeService;
use App\Billing\Subscriptions\ProviderSync;
use App\Billing\Subscriptions\RefundService;
use App\Billing\Subscriptions\SubscriptionBook;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingRefund;
use App\Models\Billing\EntitlementOverride;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use App\Models\Restaurant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Staff actions on one restaurant's billing. Provider actions use the same services as owners do. */
class SubscriptionAdministration
{
    public function __construct(
        private PlatformAudit $audit,
        private PlatformActor $actor,
        private SubscriptionBook $book,
        private EntitlementResolver $resolver,
        private PlanChangeService $changes,
        private RefundService $refunds,
        private ProviderSync $sync,
        private EventProcessor $events,
        private UsageMeter $usage,
    ) {}

    public function extendTrial(Restaurant $restaurant, CarbonInterface $endsAt, string $reason): void
    {
        $this->book->write($restaurant->id, function (BillingAccount $account) use ($restaurant, $endsAt, $reason) {
            $trial = $account->currentSubscription;
            if ($trial?->source !== SubscriptionSource::Trial || !$endsAt->gt($trial->trial_ends_at)) {
                throw ValidationException::withMessages(['ends_at' => 'Choose a date after the current trial ends. Only a trial can be extended.']);
            }
            $before = ['trial_ends_at' => $trial->trial_ends_at->toIso8601String()];
            $trial->update(['trial_ends_at' => $endsAt, 'current_period_end' => $endsAt, 'status' => SubscriptionStatus::Trialing]);
            $this->logChange($trial, ChangeType::TrialExtension, $trial->plan_version_id, $endsAt, $reason);
            $this->audit->record('subscription.trial_extended', 'succeeded', $trial, $restaurant->id, $reason, $before, ['trial_ends_at' => $endsAt->toIso8601String()]);
        });
    }

    /** Gives transitional or complimentary access that ends on a fixed date. */
    public function assign(Restaurant $restaurant, Plan $plan, CarbonInterface $endsAt, string $reason): Subscription
    {
        $version = $plan->currentVersion() ?? throw ValidationException::withMessages(['plan' => 'This plan has no published version.']);

        return $this->book->write($restaurant->id, function (BillingAccount $account) use ($restaurant, $version, $plan, $endsAt, $reason) {
            $current = $account->currentSubscription;
            if ($current?->isPaid() && in_array($this->resolver->resolve($restaurant->id)->state, [AccessState::Active, AccessState::Grace], true)) {
                throw ValidationException::withMessages(['plan' => 'This restaurant pays for a plan. Cancel it or use an override instead.']);
            }
            $before = ['plan' => $current?->planVersion->plan->code, 'source' => $current?->source->value];
            $assigned = $this->book->assign($account, $version, $endsAt);
            $this->logChange($assigned, ChangeType::Assignment, $version->id, now(), $reason);
            $this->audit->record('subscription.assigned', 'succeeded', $assigned, $restaurant->id, $reason, $before,
                ['plan' => $plan->code, 'version' => $version->version, 'ends_at' => $endsAt->toIso8601String()]);

            return $assigned;
        });
    }

    public function scheduleChange(Restaurant $restaurant, PlanPrice $price, string $reason): SubscriptionChange
    {
        return $this->audit->provider('subscription.change_scheduled', $restaurant, $restaurant->id, $reason, $this->currentPlan($restaurant),
            fn () => $this->changes->schedule($restaurant->id, $price, $this->actor->id(), reason: $reason),
            fn (SubscriptionChange $change) => ['plan_price_id' => $price->id, 'effective_at' => $change->effective_at->toIso8601String()]);
    }

    public function cancel(Restaurant $restaurant, string $reason): SubscriptionChange
    {
        return $this->audit->provider('subscription.cancelled', $restaurant, $restaurant->id, $reason, $this->currentPlan($restaurant),
            fn () => $this->changes->cancel($restaurant->id, $this->actor->id(), $reason),
            fn (SubscriptionChange $change) => ['effective_at' => $change->effective_at->toIso8601String()]);
    }

    public function undoChange(Restaurant $restaurant, string $reason): void
    {
        $this->audit->provider('subscription.change_undone', $restaurant, $restaurant->id, $reason, [], fn () => $this->changes->resume($restaurant->id));
    }

    public function refund(BillingInvoice $invoice, int $amount, string $reason): BillingRefund
    {
        return $this->audit->provider('invoice.refund_requested', $invoice, $invoice->restaurant_id, $reason, ['refunded_amount' => $invoice->refunded_amount],
            fn () => $this->refunds->request($invoice, $amount, $this->actor->id(), $reason),
            fn (BillingRefund $refund) => ['amount' => $refund->amount, 'currency' => $refund->currency, 'status' => $refund->status]);
    }

    public function grantOverride(Restaurant $restaurant, string $kind, string $key, int $value, CarbonInterface $expiresAt, string $reason): EntitlementOverride
    {
        return DB::transaction(function () use ($restaurant, $kind, $key, $value, $expiresAt, $reason) {
            Restaurant::lockForUpdate()->findOrFail($restaurant->id);
            // One override per feature or limit at a time keeps the effective value obvious.
            EntitlementOverride::where(['restaurant_id' => $restaurant->id, 'kind' => $kind, 'key' => $key])->inEffect()
                ->update(['revoked_at' => now(), 'revoked_by' => $this->actor->id()]);
            $override = EntitlementOverride::create([
                'restaurant_id' => $restaurant->id, 'kind' => $kind, 'key' => $key, 'value' => $value, 'starts_at' => now(),
                'expires_at' => $expiresAt, 'reason' => $reason, 'granted_by' => $this->actor->id(),
            ]);
            $this->audit->record('override.granted', 'succeeded', $override, $restaurant->id, $reason, [],
                ['key' => $key, 'value' => $value, 'expires_at' => $expiresAt->toIso8601String()]);

            return $override;
        });
    }

    public function revokeOverride(EntitlementOverride $override, string $reason): void
    {
        $this->audit->change('override.revoked', $override, $override->restaurant_id, $reason, $override->only(['key', 'value']), function () use ($override) {
            Restaurant::lockForUpdate()->findOrFail($override->restaurant_id);
            $override->update(['revoked_at' => $override->revoked_at ?? now(), 'revoked_by' => $this->actor->id()]);
        });
    }

    public function correctUsage(Restaurant $restaurant, int $used, string $reason): void
    {
        $this->audit->change('usage.corrected', $restaurant, $restaurant->id, $reason, ['used' => $this->usage->used($restaurant->id)], function () use ($restaurant, $used, $reason) {
            Restaurant::lockForUpdate()->findOrFail($restaurant->id);
            $this->usage->correct($restaurant->id, $used, $this->actor->id(), $reason);
        }, fn () => ['used' => $used]);
    }

    public function refresh(Restaurant $restaurant, string $reason): void
    {
        $this->audit->provider('subscription.refreshed', $restaurant, $restaurant->id, $reason, [], fn () => $this->sync->sync($restaurant->id));
    }

    /** Runs the stored event again. Its processor recognises work that was already done. */
    public function retryEvent(BillingEvent $event, string $reason): BillingEvent
    {
        if ($event->status === EventStatus::Processed) {
            throw ValidationException::withMessages(['event' => 'This event was already processed.']);
        }

        return $this->audit->provider('event.retried', $event, $event->restaurant_id, $reason, ['status' => $event->status->value], function () use ($event) {
            $this->events->process($event->id);

            return $event->refresh();
        }, fn (BillingEvent $event) => ['status' => $event->status->value, 'outcome' => $event->outcome]);
    }

    private function logChange(Subscription $subscription, ChangeType $type, int $versionId, CarbonInterface $effectiveAt, string $reason): void
    {
        SubscriptionChange::create([
            'restaurant_id' => $subscription->restaurant_id, 'subscription_id' => $subscription->id, 'type' => $type, 'to_plan_version_id' => $versionId,
            'status' => ChangeStatus::Applied, 'effective_at' => $effectiveAt, 'confirmed_at' => now(), 'applied_at' => now(),
            'requested_by' => $this->actor->id(), 'reason' => $reason,
        ]);
    }

    private function currentPlan(Restaurant $restaurant): array
    {
        $subscription = BillingAccount::where('restaurant_id', $restaurant->id)->first()?->currentSubscription;

        return ['plan' => $subscription?->planVersion->plan->code, 'plan_price_id' => $subscription?->plan_price_id];
    }
}
