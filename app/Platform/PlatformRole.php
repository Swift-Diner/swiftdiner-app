<?php

namespace App\Platform;

enum PlatformRole: string
{
    case Administrator = 'administrator';
    case BillingOperator = 'billing_operator';
    case Support = 'support';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Platform administrator',
            self::BillingOperator => 'Billing operator',
            self::Support => 'Support',
        };
    }

    /**
     * Refunds, overrides, and account recovery are granted to a person on top of the role.
     *
     * @return list<PlatformPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrator => PlatformPermission::cases(),
            self::BillingOperator => [
                PlatformPermission::View, PlatformPermission::ChangeSubscriptions, PlatformPermission::ExtendTrials, PlatformPermission::Reconcile,
            ],
            self::Support => [PlatformPermission::View],
        };
    }

    /**
     * Rights that can be added to a role. The rest belong to administrators only.
     *
     * @return list<PlatformPermission>
     */
    public static function grantable(): array
    {
        return [
            PlatformPermission::RecoverUsers, PlatformPermission::RevokeSessions, PlatformPermission::Refund,
            PlatformPermission::CorrectUsage, PlatformPermission::DraftPlans, PlatformPermission::ViewAudit,
        ];
    }
}
