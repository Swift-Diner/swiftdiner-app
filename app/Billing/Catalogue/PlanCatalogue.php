<?php

namespace App\Billing\Catalogue;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\Feature;
use App\Billing\Enums\Interval;
use App\Billing\Enums\Limit;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderPlan;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Drafts, publishes, and retires plan versions. Published versions never change. */
class PlanCatalogue
{
    public function __construct(private BillingProvider $provider) {}

    /** Starts from the newest version, without its prices because every version needs its own. */
    public function draft(Plan $plan): PlanVersion
    {
        return DB::transaction(function () use ($plan) {
            $plan = Plan::lockForUpdate()->findOrFail($plan->id);
            if ($plan->retired_at) {
                throw ValidationException::withMessages(['plan' => 'This plan is retired.']);
            }
            if ($draft = $plan->versions()->where('status', PlanVersion::DRAFT)->first()) {
                return $draft;
            }
            $latest = $plan->versions()->with(['features', 'limits'])->orderByDesc('version')->first();

            return $this->create($plan, ($latest?->version ?? 0) + 1,
                $latest?->featureMap() ?? array_fill_keys(array_column(Feature::cases(), 'value'), false),
                $latest?->limitMap() ?? array_fill_keys(array_column(Limit::cases(), 'value'), 0));
        });
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, int>  $limits
     */
    public function create(Plan $plan, int $number, array $features, array $limits): PlanVersion
    {
        $version = $plan->versions()->create(['version' => $number, 'status' => PlanVersion::DRAFT]);
        $this->setAllowances($version, $features, $limits);

        return $version;
    }

    /** @param  list<array{interval: string, currency: string, amount: int, provider_plan_code: ?string}>  $prices */
    public function update(PlanVersion $version, array $features, array $limits, array $prices): PlanVersion
    {
        return DB::transaction(function () use ($version, $features, $limits, $prices) {
            $version = $this->lockDraft($version);
            $this->setAllowances($version, $features, $limits);
            $version->prices()->get()->each->delete();
            $this->setPrices($version, $prices);

            return $version->load(['prices', 'features', 'limits']);
        });
    }

    /** Checks each price against Paystack, then freezes the version and puts it on sale. */
    public function publish(PlanVersion $version): PlanVersion
    {
        $version->load(['prices', 'features', 'limits', 'plan']);
        $problems = $this->problems($version);
        if (!$problems) {
            foreach ($version->prices as $price) {
                $problems = array_merge($problems, $this->verify($price));
            }
        }
        if ($problems) {
            throw ValidationException::withMessages(['version' => $problems]);
        }

        return DB::transaction(function () use ($version) {
            $checked = $version->prices->map(fn (PlanPrice $price) => $price->only(['id', 'amount', 'currency', 'provider_plan_code']))->all();
            $version = $this->lockDraft($version);
            $current = $version->prices()->get()->map(fn (PlanPrice $price) => $price->only(['id', 'amount', 'currency', 'provider_plan_code']))->all();
            if ($checked != $current) {
                throw ValidationException::withMessages(['version' => 'The prices changed while they were being checked. Publish again.']);
            }
            $version->prices()->get()->each->update(['provider_verified_at' => now()]);
            $version->update(['status' => PlanVersion::PUBLISHED, 'published_at' => now()]);

            return $version->load(['prices', 'features', 'limits']);
        });
    }

    /** Makes the pilot allocations usable for trials and assigned access. It has no price, so it cannot be bought. */
    /**
     * Publishes prices that have no Paystack plan yet. Owners can see them, and can pay once link() has run.
     *
     * @param  list<array{interval: string, currency: string, amount: int}>  $prices
     */
    public function publishUnlinked(PlanVersion $version, array $prices): void
    {
        $this->setPrices($version, $prices);
        $version->update(['status' => PlanVersion::PUBLISHED, 'published_at' => now()]);
    }

    /** Creates the Paystack plan for a price that has none. */
    public function link(PlanPrice $price): void
    {
        $plan = $this->provider->createPlan("{$price->version->plan->name} ({$price->interval->value})", $price->interval->value, $price->amount, $price->currency);
        if (!$this->matches($plan, $price)) {
            throw new ProviderException('Paystack created a plan that does not match the price.', temporary: false);
        }
        $price->update(['provider_plan_code' => $plan->code, 'provider_verified_at' => now()]);
    }

    /** Stops new sales. Current subscribers and their history stay as they are. */
    public function retire(Plan $plan): void
    {
        $plan->update(['retired_at' => $plan->retired_at ?? now()]);
    }

    /** @return list<string> */
    private function problems(PlanVersion $version): array
    {
        $problems = [];
        foreach (Feature::cases() as $feature) {
            if (!$version->features->contains('feature', $feature->value)) {
                $problems[] = "Choose whether {$feature->label()} is included.";
            }
        }
        foreach (Limit::cases() as $limit) {
            if (!$version->limits->contains('limit_key', $limit->value)) {
                $problems[] = "Set a limit for {$limit->label()}.";
            }
        }
        $byCurrency = $version->prices->groupBy('currency');
        foreach ($byCurrency as $currency => $prices) {
            if ($prices->pluck('interval')->unique()->count() !== count(Interval::cases())) {
                $problems[] = "Add a monthly and an annual price in {$currency}.";
            }
        }
        if ($byCurrency->isEmpty()) {
            $problems[] = 'Add a monthly and an annual price.';
        }
        if ($version->prices->contains(fn (PlanPrice $price) => $price->amount < 1 || !$price->provider_plan_code)) {
            $problems[] = 'Every price needs an amount and its own Paystack plan code.';
        }

        return $problems;
    }

    /** @return list<string> */
    private function verify(PlanPrice $price): array
    {
        return $this->matches($this->provider->plan($price->provider_plan_code), $price) ? [] : ["Paystack plan {$price->provider_plan_code} does not match the {$price->interval->value} {$price->currency} price."];
    }

    private function matches(ProviderPlan $plan, PlanPrice $price): bool
    {
        return $plan->amount === $price->amount && $plan->currency === $price->currency && $plan->interval === $price->interval->value;
    }

    private function setPrices(PlanVersion $version, array $prices): void
    {
        foreach ($prices as $price) {
            $version->prices()->create([
                'interval' => $price['interval'], 'currency' => strtoupper($price['currency']),
                'amount' => $price['amount'], 'provider_plan_code' => $price['provider_plan_code'] ?? null,
            ]);
        }
    }

    private function setAllowances(PlanVersion $version, array $features, array $limits): void
    {
        foreach (Feature::cases() as $feature) {
            $version->features()->updateOrCreate(['feature' => $feature->value], ['enabled' => (bool) ($features[$feature->value] ?? false)]);
        }
        foreach (Limit::cases() as $limit) {
            $version->limits()->updateOrCreate(['limit_key' => $limit->value], ['value' => max(0, (int) ($limits[$limit->value] ?? 0))]);
        }
    }

    private function lockDraft(PlanVersion $version): PlanVersion
    {
        $version = PlanVersion::lockForUpdate()->findOrFail($version->id);
        if (!$version->isDraft()) {
            throw ValidationException::withMessages(['version' => 'This version is already published. Create a new version instead.']);
        }

        return $version;
    }
}
