<?php

namespace App\Billing\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessBillingEvent implements ShouldQueue
{
    use Queueable;

    /** Failures are recorded on the event and retried by billing:reconcile, so the job runs once. */
    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $eventId) {}

    public function handle(EventProcessor $processor): void
    {
        $processor->process($this->eventId);
    }
}
