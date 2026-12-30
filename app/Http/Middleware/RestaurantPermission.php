<?php

namespace App\Http\Middleware;

use App\Tenancy\RestaurantContext;
use App\Services\PermissionService;
use Closure;
use Spatie\Permission\Middleware\PermissionMiddleware;

class RestaurantPermission extends PermissionMiddleware
{
    public function handle($request, Closure $next, $permission, $guard = null)
    {
        $membership = app(RestaurantContext::class)->membership;
        if (!$membership) {
            return parent::handle($request, $next, $permission, $guard);
        }

        abort_unless($membership->isOwner() || app(PermissionService::class)->granted($membership->role, $membership->restaurant_id)
            ->intersect(explode('|', $permission))->isNotEmpty(), 403);

        return $next($request);
    }
}
