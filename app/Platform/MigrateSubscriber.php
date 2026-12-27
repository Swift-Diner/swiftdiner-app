<?php

namespace App\Platform;

use App\Models\Billing\PlanVersion;
use App\Models\Billing\Subscription;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class MigrateSubscriber implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public int $subscriptionId, public int $targetVersionId, public ?int $actorId, public string $reason) {}

    public function handle(PlanMigration $migration): void
    {
        $migration->move(Subscription::findOrFail($this->subscriptionId), PlanVersion::with('prices')->findOrFail($this->targetVersionId), $this->actorId, $this->reason);
    }
}
