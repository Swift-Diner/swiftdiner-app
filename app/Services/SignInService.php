<?php

namespace App\Services;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Resources\UserResource;
use App\Models\Platform\PlatformStaff;
use App\Models\User;
use App\Tenancy\RestaurantAccess;

/** Starts a session for someone who has already proved who they are, by password or through Google. */
class SignInService
{
    public function __construct(private RestaurantAccess $access) {}

    public static function allows(User $user): bool
    {
        return !$user->trashed() && $user->status === Status::ACTIVE && $user->is_guest !== Ask::YES;
    }

    /** @return array<string, mixed> what the dashboard needs to open, including a new token */
    public function open(User $user): array
    {
        $legacy = $this->access->allowsLegacy($user);
        $restaurants = $this->access->memberships($user);
        $selectedId = collect($restaurants)->contains('id', $user->last_restaurant_id)
            ? $user->last_restaurant_id
            : (count($restaurants) === 1 ? $restaurants[0]['id'] : null);
        $membership = $selectedId ? $user->restaurantMemberships()->with('role')->where('restaurant_id', $selectedId)->first() : null;

        return [
            'message'           => trans('all.message.login_success'),
            'token'             => $user->createToken('auth_token')->plainTextToken,
            'branch_id'         => (int)$user->branch_id,
            'user'              => new UserResource($user),
            'restaurants'       => $restaurants,
            'restaurant_id'     => $selectedId,
            'legacy_dashboard'  => $legacy,
            'platform_staff'    => PlatformStaff::active()->where('user_id', $user->id)->exists(),
            'restaurant_email_verified' => (bool) $user->restaurant_email_verified_at,
        ] + $this->access->dashboard($membership?->role ?? ($legacy ? $user->roles->first() : null), $membership?->restaurant_id);
    }
}
