<?php

namespace App\Platform;

/** Kept apart from restaurant permissions, which every restaurant Administrator receives in full. */
enum PlatformPermission: string
{
    case View = 'platform.view';
    case RecoverUsers = 'platform.users.recover';
    case RevokeSessions = 'platform.users.revoke-sessions';
    case SuspendUsers = 'platform.users.suspend';
    case SuspendRestaurants = 'platform.restaurants.suspend';
    case ManageRollout = 'platform.restaurants.rollout';
    case ApprovePayments = 'platform.restaurants.approve-payments';
    case DraftPlans = 'platform.plans.draft';
    case PublishPlans = 'platform.plans.publish';
    case MigrateVersions = 'platform.plans.migrate';
    case ChangeSubscriptions = 'platform.subscriptions.change';
    case ExtendTrials = 'platform.subscriptions.extend-trial';
    case AssignPlans = 'platform.subscriptions.assign';
    case GrantOverrides = 'platform.overrides.grant';
    case Refund = 'platform.refunds.request';
    case Reconcile = 'platform.events.reconcile';
    case CorrectUsage = 'platform.usage.correct';
    case ManageStaff = 'platform.staff.manage';
    case ManageSettings = 'platform.settings.manage';
    case ViewAudit = 'platform.audit.view';

    public function label(): string
    {
        return match ($this) {
            self::View => 'View users, restaurants, and billing',
            self::RecoverUsers => 'Send verification and account recovery emails',
            self::RevokeSessions => 'Sign users out of all devices',
            self::SuspendUsers => 'Suspend and restore accounts',
            self::SuspendRestaurants => 'Suspend and restore restaurants',
            self::ManageRollout => 'Turn limit enforcement on or off',
            self::ApprovePayments => 'Approve online diner payments',
            self::DraftPlans => 'Draft plan versions',
            self::PublishPlans => 'Publish and retire plans',
            self::MigrateVersions => 'Move subscribers to a new version',
            self::ChangeSubscriptions => 'Schedule plan changes and cancellations',
            self::ExtendTrials => 'Extend trials',
            self::AssignPlans => 'Assign temporary plans',
            self::GrantOverrides => 'Grant and revoke limit overrides',
            self::Refund => 'Request refunds',
            self::Reconcile => 'Retry events and refresh billing state',
            self::CorrectUsage => 'Correct usage counts',
            self::ManageStaff => 'Manage platform staff',
            self::ManageSettings => 'Manage platform settings and payment gateways',
            self::ViewAudit => 'Search the audit log',
        };
    }
}
