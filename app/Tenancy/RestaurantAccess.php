<?php

namespace App\Tenancy;

use App\Enums\Role as Roles;
use App\Enums\Status;
use App\Http\Resources\MenuResource;
use App\Http\Resources\PermissionResource;
use App\Libraries\AppLibrary;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\RestaurantMembership;
use App\Models\User;
use App\Services\MenuService;
use App\Services\PermissionService;
use Spatie\Permission\Models\Role;

class RestaurantAccess
{
    public function __construct(private MenuService $menus, private PermissionService $permissions) {}

    public function memberships(User $user): array
    {
        return $user->restaurantMemberships()->where('role_id', '!=', Roles::CUSTOMER)->with(['restaurant', 'role'])->get()->map(fn (RestaurantMembership $membership) => [
            'id' => $membership->restaurant_id,
            'name' => $membership->restaurant->name,
            'slug' => $membership->restaurant->slug,
            'role' => $membership->isOwner() ? 'Owner' : $membership->role->name,
            'is_owner' => $membership->isOwner(),
        ])->all();
    }

    public function allowsLegacy(User $user): bool
    {
        return !$user->workspace_registered && !$user->created_for_restaurant_id
            && !Restaurant::where('migrated_legacy', true)->exists()
            && $user->roles()->whereIn('roles.id', [Roles::ADMIN, Roles::BRANCH_MANAGER, Roles::POS_OPERATOR, Roles::CHEF, Roles::WAITER, Roles::STUFF])->exists();
    }

    public function dashboard(?Role $role, ?int $restaurantId = null): array
    {
        if (!$role) {
            return ['menu' => [], 'permission' => (object) [], 'defaultPermission' => (object) [], 'defaultMenu' => (object) []];
        }

        $menu = $this->menus->menu($role, $restaurantId);
        $permissions = PermissionResource::collection($this->permissions->permission($role, $restaurantId));
        $defaultPermission = AppLibrary::defaultPermission($permissions);

        return [
            'menu' => MenuResource::collection(collect($menu)),
            'permission' => $permissions,
            'defaultPermission' => $defaultPermission,
            'defaultMenu' => (object) AppLibrary::defaultMenu($menu, $defaultPermission),
        ];
    }

    public function branches(RestaurantMembership $membership)
    {
        $query = Branch::withoutGlobalScope('restaurant')->where('branches.restaurant_id', $membership->restaurant_id)
            ->where('branches.status', Status::ACTIVE)->whereNull('branches.archived_at');
        if (!$membership->isOwner()) {
            $query->whereIn('branches.id', $membership->branches()->withoutGlobalScope('restaurant')->select('branches.id'));
        }

        return $query;
    }
}
