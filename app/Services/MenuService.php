<?php

namespace App\Services;

use Exception;
use App\Models\Menu;
use App\Libraries\AppLibrary;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Log;
use App\Libraries\QueryExceptionLibrary;
use Spatie\Permission\Models\Permission;

class MenuService
{
    /**
     * @throws Exception
     */
    public function menu(Role $role, ?int $restaurantId = null) : array
    {
        try {
            $menus           = Menu::get()->toArray();
            $permissions     = Permission::get();
            $rolePermissions = app(PermissionService::class)->granted($role, $restaurantId);
            $permissions     = AppLibrary::permissionWithAccess($permissions, $rolePermissions);
            $permissions     = AppLibrary::pluck($permissions, 'obj', 'url');
            return AppLibrary::numericToAssociativeArrayBuilder(AppLibrary::menu($menus, $permissions));
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
