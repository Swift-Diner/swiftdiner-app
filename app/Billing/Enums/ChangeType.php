<?php

namespace App\Billing\Enums;

enum ChangeType: string
{
    case Upgrade = 'upgrade';
    case PlanAtRenewal = 'plan_at_renewal';
    case Cancellation = 'cancellation';
    case TrialExtension = 'trial_extension';
    case Assignment = 'assignment';
    case Migration = 'migration';
}
