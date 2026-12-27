<?php

namespace App\Platform;

use App\Enums\Ask;
use App\Enums\Role;
use App\Enums\Status;
use App\Models\Platform\PlatformStaff;
use App\Models\User;
use App\Services\AccountEmailService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class UserAdministration
{
    public function __construct(private PlatformAudit $audit, private PlatformActor $actor, private AccountEmailService $emails) {}

    /** @param  array{search?: ?string, status?: ?string}  $filters */
    public function search(array $filters): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return User::where('is_guest', Ask::NO)->whereNotNull('email')
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => match ($status) {
                'verified' => $query->whereNotNull('restaurant_email_verified_at'),
                'unverified' => $query->whereNull('restaurant_email_verified_at'),
                'suspended' => $query->whereNotNull('platform_suspended_at'),
            })
            ->withCount(['restaurantMemberships as staff_memberships' => fn ($members) => $members->where('role_id', '!=', Role::CUSTOMER)])
            ->orderByDesc('id')->paginate(20)->through($this->summary(...));
    }

    public function details(User $user): array
    {
        return $this->summary($user) + [
            'created_at' => $user->created_at?->toIso8601String(),
            'sessions' => $user->tokens()->count(),
            'platform_staff' => PlatformStaff::active()->where('user_id', $user->id)->exists(),
            'restaurants' => $user->restaurantMemberships()->where('role_id', '!=', Role::CUSTOMER)->with(['restaurant', 'role'])->get()
                ->map(fn ($membership) => [
                    'id' => $membership->restaurant_id, 'name' => $membership->restaurant->name,
                    'role' => $membership->isOwner() ? 'Owner' : $membership->role->name, 'is_owner' => $membership->isOwner(),
                ])->all(),
        ];
    }

    public function suspend(User $user, string $reason): void
    {
        $this->protect($user);
        $this->audit->change('user.suspended', $user, null, $reason, ['status' => $user->status], function () use ($user) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            if (!$user->platform_suspended_at) {
                $user->forceFill(['platform_prior_status' => $user->status, 'platform_suspended_at' => now(), 'status' => Status::INACTIVE])->save();
            }
            $user->tokens()->delete();
        }, fn () => ['status' => Status::INACTIVE]);
    }

    public function restore(User $user, string $reason): void
    {
        $this->protect($user);
        $this->audit->change('user.restored', $user, null, $reason, ['status' => $user->status], function () use ($user) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            if (!$user->platform_suspended_at) {
                throw ValidationException::withMessages(['user' => 'This account is not suspended.']);
            }
            // An account that its restaurant had switched off stays off.
            $user->forceFill(['status' => $user->platform_prior_status ?? Status::ACTIVE, 'platform_suspended_at' => null, 'platform_prior_status' => null])->save();

            return $user->status;
        }, fn ($status) => ['status' => $status]);
    }

    public function revokeSessions(User $user, string $reason): int
    {
        $this->protect($user);

        return $this->audit->change('user.sessions_revoked', $user, null, $reason, [], fn () => $user->tokens()->delete(), fn ($count) => ['sessions' => $count]);
    }

    public function resendVerification(User $user, ?string $reason): void
    {
        if ($user->restaurant_email_verified_at || $user->status !== Status::ACTIVE) {
            throw ValidationException::withMessages(['user' => 'Only an active account with an unverified email needs this message.']);
        }
        $this->emails->sendVerification($user);
        $this->audit->record('user.verification_sent', 'succeeded', $user, reason: $reason);
    }

    /** Emails the holder a code. Staff never see it and cannot set a password. */
    public function startRecovery(User $user, string $reason): void
    {
        $this->protect($user);
        if ($user->status !== Status::ACTIVE) {
            throw ValidationException::withMessages(['user' => 'Restore this account before starting recovery.']);
        }
        $this->emails->sendRecoveryCode($user->email);
        $this->audit->record('user.recovery_started', 'succeeded', $user, reason: $reason);
    }

    /** Colleagues' accounts are only handled by people who manage platform staff. */
    private function protect(User $user): void
    {
        abort_if($user->id === $this->actor->id(), 422, 'Use your own profile to change your account.');
        abort_if(PlatformStaff::active()->where('user_id', $user->id)->exists() && !$this->actor->can(PlatformPermission::ManageStaff),
            403, 'Only an administrator can change a platform colleague\'s account.');
    }

    private function summary(User $user): array
    {
        return [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'verified' => $user->restaurant_email_verified_at !== null,
            'suspended' => $user->platform_suspended_at !== null, 'active' => $user->status === Status::ACTIVE,
            'restaurants_count' => $user->staff_memberships ?? null,
        ];
    }
}
