<?php

namespace App\Services;

use Exception;
use App\Libraries\AppLibrary;
use App\Enums\Role as Roles;
use App\Tenancy\RestaurantContext;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use App\Http\Requests\PermissionRequest;
use App\Libraries\QueryExceptionLibrary;
use Spatie\Permission\Models\Permission;

class PermissionService
{

    /**
     * @throws Exception
     */
    public function permission(Role $role, ?int $restaurantId = null) : object
    {
        try {
            $permissions     = Permission::get();
            $rolePermissions = $this->granted($role, $restaurantId);
            return AppLibrary::permissionWithAccess($permissions, $rolePermissions);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function granted(Role $role, ?int $restaurantId): Collection
    {
        $override = $restaurantId && (int) $role->id !== Roles::ADMIN
            ? DB::table('restaurant_role_permissions')->where(['restaurant_id' => $restaurantId, 'role_id' => $role->id])->value('permission_ids')
            : null;

        return $override === null
            ? $role->permissions()->pluck('permissions.name', 'permissions.id')
            : Permission::whereIn('id', json_decode($override, true))->pluck('name', 'id');
    }

    /**
     * @throws Exception
     */
    public function update(PermissionRequest $request, Role $role) : Role
    {
        try {
            $permissions = Permission::whereIn('id', $request->input('permissions', []) ?? [])->get();
            if ($restaurant = app(RestaurantContext::class)->id()) {
                DB::table('restaurant_role_permissions')->upsert([
                    'restaurant_id' => $restaurant,
                    'role_id' => $role->id,
                    'permission_ids' => json_encode($permissions->modelKeys()),
                ], ['restaurant_id', 'role_id'], ['permission_ids']);

                return $role;
            }

            return $role->syncPermissions($permissions);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
