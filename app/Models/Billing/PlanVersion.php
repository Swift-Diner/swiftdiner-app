<?php

namespace App\Models\Billing;

use App\Billing\Enums\Feature;
use App\Billing\Enums\Limit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PlanVersion extends BillingModel
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const RETIRED = 'retired';

    protected $casts = ['version' => 'integer', 'published_at' => 'datetime', 'retired_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $version) {
            $retiring = array_diff(array_keys($version->getDirty()), ['status', 'retired_at', 'updated_at']) === []
                && $version->status === self::RETIRED;
            if ($version->getOriginal('status') !== self::DRAFT && !$retiring) {
                throw new LogicException('A published plan version cannot change. Publish a new version instead.');
            }
        });
        static::deleting(function (self $version) {
            if ($version->getOriginal('status') !== self::DRAFT) {
                throw new LogicException('A published plan version cannot be deleted.');
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    public function limits(): HasMany
    {
        return $this->hasMany(PlanLimit::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function includes(Feature $feature): bool
    {
        return (bool) $this->features->firstWhere('feature', $feature->value)?->enabled;
    }

    /** A missing limit allows nothing, so an incomplete version can never grant unlimited use. */
    public function allowance(Limit $limit): int
    {
        return (int) ($this->limits->firstWhere('limit_key', $limit->value)?->value ?? 0);
    }

    /** @return array<string, bool> */
    public function featureMap(): array
    {
        return collect(Feature::cases())->mapWithKeys(fn (Feature $feature) => [$feature->value => $this->includes($feature)])->all();
    }

    /** @return array<string, int> */
    public function limitMap(): array
    {
        return collect(Limit::cases())->mapWithKeys(fn (Limit $limit) => [$limit->value => $this->allowance($limit)])->all();
    }
}
