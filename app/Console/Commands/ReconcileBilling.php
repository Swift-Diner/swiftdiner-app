<?php

namespace App\Console\Commands;

use App\Billing\Notices\LifecycleNotices;
use App\Billing\Reconciliation\BillingReconciler;
use Illuminate\Console\Command;

class ReconcileBilling extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Finish pending payments and plan changes, retry failed provider events, and send due reminders';

    public function handle(BillingReconciler $reconciler, LifecycleNotices $notices): int
    {
        $result = $reconciler->run() + ['reminders' => $notices->run()];
        $this->table(['Task', 'Records'], collect($result)->map(fn ($count, $task) => [$task, $count])->values()->all());

        return $result['failures'] ? self::FAILURE : self::SUCCESS;
    }
}
