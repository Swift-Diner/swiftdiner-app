<?php

namespace App\Services;

use App\Enums\Role;
use App\Enums\Status;
use App\Models\FrontendOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class OrderAlertRecipients
{
    public function forOrder(FrontendOrder $order): Collection
    {
        if (!$order->restaurant_id) {
            return User::where(function ($query) use ($order) {
                $query->where(fn ($admins) => $admins->role(Role::ADMIN)->whereIn('branch_id', [0, $order->branch_id]))
                    ->orWhere(fn ($managers) => $managers->role(Role::BRANCH_MANAGER)->where('branch_id', $order->branch_id));
            })->get();
        }

        return User::where('status', Status::ACTIVE)
            ->whereHas('restaurantMemberships', fn ($membership) => $membership
                ->where('restaurant_id', $order->restaurant_id)
                ->whereIn('role_id', [Role::ADMIN, Role::BRANCH_MANAGER])
                ->where(fn ($assigned) => $assigned
                    ->whereHas('restaurant', fn ($restaurant) => $restaurant->whereColumn('restaurants.owner_id', 'restaurant_memberships.user_id'))
                    ->orWhereHas('branches', fn ($branch) => $branch->withoutGlobalScope('assigned-branches')->where('branches.id', $order->branch_id))))
            ->get();
    }
}
