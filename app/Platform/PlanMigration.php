<?php

namespace App\Platform;

use App\Billing\Enums\ChangeStatus;
use App\Billing\Enums\ChangeType;
use App\Billing\Subscriptions\PlanChangeService;
use App\Billing\Subscriptions\SubscriptionBook;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Moves subscribers of an earlier version to the plan's current one, after a preview and an approval. */
class PlanMigration
{
    public function __construct(private PlatformAudit $audit, private PlatformActor $actor, private PlanChangeService $changes, private SubscriptionBook $book) {}

    public function preview(PlanVersion $from): array
    {
        $target = $this->target($from);
        $rows = $this->subscribers($from)->map(fn (Subscription $subscription) => [
            'restaurant_id' => $subscription->restaurant_id, 'restaurant' => $subscription->restaurant->name,
            'source' => $subscription->source->value, 'effective_at' => $subscription->isPaid() ? $subscription->current_period_end?->toIso8601String() : null,
            'from' => $subscription->price?->summary(), 'to' => $this->matchingPrice($subscription, $target)?->summary(),
            'problem' => $this->problem($subscription, $target),
        ]);

        return [
            'plan' => $from->plan->name, 'from_version' => $from->version, 'to_version' => $target->version,
            'limits' => ['from' => $from->limitMap(), 'to' => $target->limitMap()], 'features' => ['from' => $from->featureMap(), 'to' => $target->featureMap()],
            'restaurants' => $rows->values()->all(), 'eligible' => $rows->whereNull('problem')->count(),
        ];
    }

    /** The approver states how many restaurants they saw, so a changed list needs a new look. */
    public function approve(PlanVersion $from, int $expected, string $reason): int
    {
        $target = $this->target($from);
        $eligible = $this->subscribers($from)->filter(fn (Subscription $subscription) => !$this->problem($subscription, $target));
        if ($eligible->count() !== $expected || $expected === 0) {
            throw ValidationException::withMessages(['expected' => 'The list of restaurants changed. Review it again before you approve.']);
        }
        $this->audit->record('plan.migration_approved', 'succeeded', $from, reason: $reason, after: [
            'to_version' => $target->version, 'restaurants' => $eligible->pluck('restaurant_id')->all(),
        ]);
        foreach ($eligible as $subscription) {
            MigrateSubscriber::dispatch($subscription->id, $target->id, $this->actor->id(), $reason);
        }

        return $expected;
    }

    /** Paying restaurants move at their next renewal. Trials and assigned plans have no renewal, so they move now. */
    public function move(Subscription $subscription, PlanVersion $target, ?int $actorId, string $reason): void
    {
        $subscription->loadMissing(['price', 'planVersion.plan']);
        if ($this->problem($subscription, $target) || $subscription->plan_version_id === $target->id) {
            return;
        }
        if ($subscription->isPaid()) {
            $this->changes->schedule($subscription->restaurant_id, $this->matchingPrice($subscription, $target), $actorId, ChangeType::Migration, $reason);

            return;
        }
        $this->book->write($subscription->restaurant_id, function (BillingAccount $account) use ($subscription, $target, $actorId, $reason) {
            if ($account->current_subscription_id !== $subscription->id) {
                return;
            }
            $this->book->applyScheduled($account, SubscriptionChange::create([
                'restaurant_id' => $subscription->restaurant_id, 'subscription_id' => $subscription->id, 'type' => ChangeType::Migration,
                'to_plan_version_id' => $target->id, 'status' => ChangeStatus::Scheduled, 'effective_at' => now(), 'confirmed_at' => now(),
                'requested_by' => $actorId, 'reason' => $reason,
            ]));
        });
    }

    private function target(PlanVersion $from): PlanVersion
    {
        $target = $from->plan->currentVersion();
        if (!$target || $target->id === $from->id || $from->isDraft()) {
            throw ValidationException::withMessages(['version' => 'Publish a newer version of this plan first.']);
        }

        return $target->load(['prices', 'features', 'limits']);
    }

    /** @return Collection<int, Subscription> */
    private function subscribers(PlanVersion $from): Collection
    {
        return Subscription::where('plan_version_id', $from->id)->whereNull('ended_at')->with(['restaurant', 'price', 'planVersion.plan'])
            ->whereIn('id', BillingAccount::whereNotNull('current_subscription_id')->select('current_subscription_id'))->orderBy('id')->get();
    }

    private function problem(Subscription $subscription, PlanVersion $target): ?string
    {
        return match (true) {
            !$subscription->isPaid() => null,
            $subscription->openChange() !== null || $subscription->cancel_at_period_end => 'Already has a scheduled change.',
            !$this->matchingPrice($subscription, $target) => 'The new version has no price with the same interval and currency.',
            !$this->matchingPrice($subscription, $target)->isPayable() => 'The new price has no Paystack plan yet.',
            !$subscription->provider_subscription_code || $subscription->current_period_end->isPast() => 'The current renewal is not settled.',
            default => null,
        };
    }

    private function matchingPrice(Subscription $subscription, PlanVersion $target): ?PlanPrice
    {
        return $target->prices->first(fn (PlanPrice $price) => $price->interval === $subscription->price?->interval && $price->currency === $subscription->price->currency);
    }
}
