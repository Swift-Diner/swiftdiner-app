<?php

namespace App\Platform;

use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Platform\PlatformStaff;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffDirectory
{
    public function __construct(private PlatformAudit $audit, private PlatformActor $actor, private PlatformMfa $mfa) {}

    /** @param  list<string>  $extra */
    public function assign(User $user, PlatformRole $role, array $extra, string $reason): PlatformStaff
    {
        if (!$user->restaurant_email_verified_at || $user->status !== Status::ACTIVE || $user->is_guest === Ask::YES) {
            throw ValidationException::withMessages(['email' => 'Choose an active account with a verified email address.']);
        }
        if ($user->id === $this->actor->id()) {
            throw ValidationException::withMessages(['email' => 'Ask another administrator to change your own access.']);
        }

        return DB::transaction(function () use ($user, $role, $extra, $reason) {
            $staff = $this->lockAll()->firstWhere('user_id', $user->id);
            $before = $staff ? $this->describe($staff) : [];
            if ($staff && $staff->role === PlatformRole::Administrator && $role !== PlatformRole::Administrator) {
                $this->keepAnAdministrator($staff);
            }
            $returning = $staff?->revoked_at !== null;
            $staff ??= new PlatformStaff(['user_id' => $user->id]);
            $staff->fill([
                'role' => $role, 'assigned_by' => $this->actor->id(), 'revoked_at' => null,
                'extra_permissions' => array_values(array_intersect($extra, array_column(PlatformRole::grantable(), 'value'))),
            ])->save();
            if ($returning) {
                $this->mfa->reset($staff);
            }
            $this->audit->record('staff.assigned', 'succeeded', $user, reason: $reason, before: $before, after: $this->describe($staff));

            return $staff;
        });
    }

    public function revoke(PlatformStaff $staff, string $reason): void
    {
        if ($staff->user_id === $this->actor->id()) {
            throw ValidationException::withMessages(['staff' => 'Ask another administrator to remove your own access.']);
        }
        DB::transaction(function () use ($staff, $reason) {
            $staff = $this->lockAll()->firstWhere('id', $staff->id);
            $this->keepAnAdministrator($staff);
            $before = $this->describe($staff);
            $staff->update(['revoked_at' => $staff->revoked_at ?? now()]);
            DB::table('platform_verifications')->where('user_id', $staff->user_id)->delete();
            $this->audit->record('staff.revoked', 'succeeded', $staff->user, reason: $reason, before: $before);
        });
    }

    public function resetMfa(PlatformStaff $staff, string $reason): void
    {
        if ($staff->user_id === $this->actor->id()) {
            throw ValidationException::withMessages(['staff' => 'Ask another administrator to reset your authenticator.']);
        }
        $this->audit->change('staff.mfa_reset', $staff->user, null, $reason, [], fn () => $this->mfa->reset($staff));
    }

    /** Locking every row makes simultaneous removals of the last two administrators wait for each other. */
    private function lockAll()
    {
        return PlatformStaff::orderBy('id')->lockForUpdate()->get();
    }

    private function keepAnAdministrator(PlatformStaff $staff): void
    {
        if ($staff->role === PlatformRole::Administrator && !$staff->revoked_at
            && PlatformStaff::active()->where('role', PlatformRole::Administrator)->whereKeyNot($staff->id)->doesntExist()) {
            throw ValidationException::withMessages(['staff' => 'At least one platform administrator is required.']);
        }
    }

    private function describe(PlatformStaff $staff): array
    {
        return ['role' => $staff->role->value, 'extra_permissions' => $staff->extra_permissions ?? [], 'active' => $staff->revoked_at === null];
    }
}
