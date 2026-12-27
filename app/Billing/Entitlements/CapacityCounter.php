<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\Limit;
use App\Enums\Role;
use App\Enums\Status;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Counts what a restaurant currently uses from the live records. */
class CapacityCounter
{
    public const LIMITS = [Limit::Branches, Limit::StaffSeats, Limit::DiningTables, Limit::MenuItems];

    public function count(int $restaurantId, Limit $limit): int
    {
        return match ($limit) {
            Limit::Branches => $this->activeBranches($restaurantId)->count(),
            Limit::DiningTables => DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('status', Status::ACTIVE)
                ->whereIn('branch_id', $this->activeBranches($restaurantId)->select('id'))->count(),
            Limit::MenuItems => DB::table('items')->where('restaurant_id', $restaurantId)->where('status', Status::ACTIVE)
                ->whereNull('deleted_at')->count(),
            Limit::StaffSeats => $this->staffSeats($restaurantId),
            Limit::MonthlyOrders => throw new InvalidArgumentException('Orders are metered, not counted.'),
        };
    }

    /**
     * @param  list<Limit>  $limits
     * @return array<string, int>
     */
    public function counts(int $restaurantId, array $limits = self::LIMITS): array
    {
        return collect($limits)->mapWithKeys(fn (Limit $limit) => [$limit->value => $this->count($restaurantId, $limit)])->all();
    }

    private function activeBranches(int $restaurantId): Builder
    {
        return DB::table('branches')->where('restaurant_id', $restaurantId)->where('status', Status::ACTIVE)->whereNull('archived_at');
    }

    /** One seat per staff member, plus one per open invitation to somebody who is not staff yet. */
    private function staffSeats(int $restaurantId): int
    {
        $staff = DB::table('restaurant_memberships')->where('restaurant_memberships.restaurant_id', $restaurantId)
            ->where('restaurant_memberships.role_id', '!=', Role::CUSTOMER);
        $invited = DB::table('restaurant_invitations')->where('restaurant_id', $restaurantId)
            ->whereNull('accepted_at')->where('expires_at', '>', now())
            ->whereNotIn(DB::raw('LOWER(restaurant_invitations.email)'), (clone $staff)
                ->join('users', 'users.id', '=', 'restaurant_memberships.user_id')
                ->whereNotNull('users.email')->select(DB::raw('LOWER(users.email)')));

        return $staff->count() + $invited->count();
    }
}
