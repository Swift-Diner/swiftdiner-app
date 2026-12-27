<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\AccessState;
use App\Billing\Enums\Feature;
use App\Billing\Enums\Limit;
use App\Billing\Notices\UsageNotices;
use App\Models\Restaurant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place that decides whether a restaurant may use a feature, add capacity, or take an
 * order. Callers check role and branch permission first.
 */
class EntitlementService
{
    public function __construct(
        private EntitlementResolver $resolver,
        private CapacityCounter $capacity,
        private UsageMeter $usage,
        private UsageNotices $notices,
    ) {}

    public function for(int $restaurantId): Entitlements
    {
        return $this->resolver->resolve($restaurantId);
    }

    public function requireFeature(int $restaurantId, Feature $feature): void
    {
        $this->assertFeature($restaurantId, $this->for($restaurantId), $feature);
    }

    /**
     * Runs a write that can add branches, tables, items, or seats. The restaurant row is locked
     * first, and the write is rolled back when it raises a count above its limit. Writes that leave
     * a count the same or lower always succeed, even when the restaurant is already over a limit.
     *
     * @template T
     *
     * @param  int|null  $restaurantId  Null for the single-restaurant installation, which has no plan.
     * @param  list<Limit>  $limits
     * @param  Closure(?Restaurant): T  $write
     * @return T
     */
    public function guardCapacity(?int $restaurantId, array $limits, Closure $write): mixed
    {
        if (!$restaurantId) {
            return DB::transaction(fn () => $write(null));
        }

        return DB::transaction(function () use ($restaurantId, $limits, $write) {
            $restaurant = Restaurant::lockForUpdate()->findOrFail($restaurantId);
            $before = $this->capacity->counts($restaurantId, $limits);
            $result = $write($restaurant);
            $after = $this->capacity->counts($restaurantId, $limits);

            $increased = array_filter($limits, fn (Limit $limit) => $after[$limit->value] > $before[$limit->value]);
            if ($increased) {
                $entitlements = $this->for($restaurantId);
                foreach ($increased as $limit) {
                    $this->assertCapacity($restaurantId, $entitlements, $limit, $before[$limit->value], $after[$limit->value]);
                }
            }

            return $result;
        });
    }

    /** Call while holding the restaurant lock, before writing the order. */
    public function reserveOrder(int $restaurantId, bool $pos): void
    {
        $entitlements = $this->for($restaurantId);
        $key = Limit::MonthlyOrders;
        $this->assertActivity($restaurantId, $entitlements, $key->value);
        if ($pos) {
            $this->assertFeature($restaurantId, $entitlements, Feature::Pos);
        }

        $limit = $entitlements->limit($key);
        $used = $this->usage->lockedUsage($restaurantId);
        if ($limit !== null && $entitlements->isOpen() && $used >= $limit) {
            $this->deny($restaurantId, $entitlements, EntitlementDenied::limit($key, $limit, $used, 1, $this->usage->resetsAt()));
        }

        $used = $this->usage->increment($restaurantId);
        if ($limit !== null) {
            DB::afterCommit(fn () => $this->notices->orderUsage($restaurantId, $used, $limit, $this->usage->periodStart()));
        }
    }

    /** Whether guests can place a new order right now. */
    public function acceptsOrders(int $restaurantId): bool
    {
        $entitlements = $this->for($restaurantId);
        if ($entitlements->suspension) {
            return false;
        }
        if (!$entitlements->enforced) {
            return true;
        }

        return $entitlements->isOpen() && $this->usage->used($restaurantId) < $entitlements->limit(Limit::MonthlyOrders);
    }

    private function assertFeature(int $restaurantId, Entitlements $entitlements, Feature $feature): void
    {
        // Taking a new POS order is new activity. Other screens stay available to finish existing work.
        if ($entitlements->suspension && $feature === Feature::Pos) {
            throw EntitlementDenied::suspended($feature->value, $entitlements->suspension->support_contact);
        }
        if (!$entitlements->allows($feature)) {
            $this->deny($restaurantId, $entitlements, $entitlements->isOpen()
                ? EntitlementDenied::feature($feature) : EntitlementDenied::inactive($feature->value));
        }
    }

    private function assertCapacity(int $restaurantId, Entitlements $entitlements, Limit $limit, int $before, int $after): void
    {
        $this->assertActivity($restaurantId, $entitlements, $limit->value);
        $allowed = $entitlements->limit($limit);
        if ($allowed !== null && $entitlements->isOpen() && $after > $allowed) {
            $this->deny($restaurantId, $entitlements, EntitlementDenied::limit($limit, $allowed, $before, $after - $before));
        }
    }

    private function assertActivity(int $restaurantId, Entitlements $entitlements, string $key): void
    {
        // Suspension is a deliberate decision about one restaurant, so it applies during rollout too.
        if ($entitlements->suspension) {
            throw EntitlementDenied::suspended($key, $entitlements->suspension->support_contact);
        }
        if (!$entitlements->isOpen()) {
            $this->deny($restaurantId, $entitlements, EntitlementDenied::inactive($key));
        }
    }

    private function deny(int $restaurantId, Entitlements $entitlements, EntitlementDenied $denial): void
    {
        if ($entitlements->enforced) {
            throw $denial;
        }
        if ($entitlements->state !== AccessState::Unmanaged) {
            Log::info('Entitlement would be denied.', ['restaurant_id' => $restaurantId, 'state' => $entitlements->state->value] + $denial->context());
        }
    }
}
