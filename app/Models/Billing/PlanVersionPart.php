<?php

namespace App\Models\Billing;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A price, feature, or limit. It freezes as soon as its version is published. */
abstract class PlanVersionPart extends BillingModel
{
    protected static function booted(): void
    {
        $freeze = function (self $part) {
            $version = PlanVersion::find($part->getOriginal('plan_version_id') ?? $part->plan_version_id);
            if (!$version?->isDraft()) {
                throw new LogicException('Prices, features, and limits cannot change after a plan version is published.');
            }
        };
        static::creating($freeze);
        static::updating(fn (self $part) => $part->mayChangeWhenPublished() ? null : $freeze($part));
        static::deleting($freeze);
    }

    protected function mayChangeWhenPublished(): bool
    {
        return false;
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class, 'plan_version_id');
    }
}
