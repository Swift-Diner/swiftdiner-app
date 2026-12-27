<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\AccessState;
use App\Billing\Enums\Feature;
use App\Billing\Enums\Limit;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\RestaurantSuspension;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionChange;
use Carbon\CarbonInterface;

/** What one restaurant may do at one moment. */
final readonly class Entitlements
{
    /**
     * @param  array<string, bool>  $features
     * @param  array<string, int>  $limits
     */
    public function __construct(
        public AccessState $state,
        public bool $enforced,
        public ?PlanVersion $plan = null,
        public ?Subscription $subscription = null,
        public ?SubscriptionChange $openChange = null,
        public ?CarbonInterface $accessEndsAt = null,
        public ?RestaurantSuspension $suspension = null,
        private array $features = [],
        private array $limits = [],
    ) {}

    public function isOpen(): bool
    {
        return $this->state->isOpen();
    }

    public function allows(Feature $feature): bool
    {
        return $this->state === AccessState::Unmanaged || ($this->isOpen() && ($this->features[$feature->value] ?? false));
    }

    /** Null means that no limit applies, which is only true before a restaurant is managed. */
    public function limit(Limit $limit): ?int
    {
        return $this->state === AccessState::Unmanaged ? null : ($this->limits[$limit->value] ?? 0);
    }

    /** @return array<string, bool> */
    public function featureMap(): array
    {
        return collect(Feature::cases())->mapWithKeys(fn (Feature $feature) => [$feature->value => $this->allows($feature)])->all();
    }
}
