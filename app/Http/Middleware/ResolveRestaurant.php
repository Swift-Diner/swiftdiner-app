<?php

namespace App\Http\Middleware;

use App\Enums\Status;
use App\Enums\Role;
use App\Models\DefaultAccess;
use App\Models\Restaurant;
use App\Models\User;
use App\Tenancy\RestaurantAccess;
use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantPeople;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ResolveRestaurant
{
    public function __construct(private RestaurantContext $context, private RestaurantAccess $access) {}

    public function handle(Request $request, Closure $next, string $surface = 'admin'): Response
    {
        try {
            if ($surface === 'admin' || $request->headers->has('X-Restaurant-Id')) {
                $this->resolveMember($request);
                if ($surface === 'admin' && $this->context->membership) {
                    $this->authorizeExistingAction($request);
                }
            } elseif ($surface === 'public') {
                $this->resolveTable($request);
            }

            return $next($request);
        } finally {
            $this->context->restaurant = $this->context->membership = null;
            $this->context->branchId = $this->context->tableId = null;
            $this->context->legacyAdmin = false;
        }
    }

    private function authorizeExistingAction(Request $request): void
    {
        $name = $request->route()->getName() ?? '';
        $owner = $this->context->membership->isOwner();
        $write = !$request->isMethodSafe();
        abort_if($request->routeIs('admin.setting.license.*', 'admin.setting.analytic-section.*'), 403);
        abort_if($write && $request->routeIs(
            'admin.setting.currency.*', 'admin.setting.language.*', 'admin.setting.role.*', 'admin.setting.permission.*',
            'admin.setting.notification.*', 'admin.setting.analytic.*', 'admin.setting.mail.*', 'admin.setting.sms-gateway.*',
        ), 403, 'Shared settings require platform access.');
        abort_if($write && !$owner && $request->routeIs('admin.administrator.*'), 403, 'Only the restaurant owner can manage administrators.');
        foreach (['employee' => null, 'customer' => Role::CUSTOMER, 'waiter' => Role::WAITER, 'chef' => Role::CHEF, 'administrator' => Role::ADMIN] as $parameter => $role) {
            if ($request->routeIs('admin.'.$parameter.'.*') && ($person = $request->route($parameter))) {
                app(RestaurantPeople::class)->membership($person instanceof User ? $person->id : (int) $person, $write, $role);
                break;
            }
        }
        abort_if($request->routeIs(
            'admin.setting.company.*', 'admin.setting.site.*', 'admin.setting.mail.*', 'admin.setting.payment-gateway.*',
            'admin.setting.sms-gateway.*', 'admin.setting.notification.*', 'admin.setting.analytic.*',
        ) && !$owner, 403);
        abort_if($write && !$owner && (str_starts_with($name, 'admin.setting.') || $request->routeIs('admin.dining-table.*')), 403);

    }

    private function resolveMember(Request $request): void
    {
        $user = Auth::guard('sanctum')->user();
        abort_unless($user && $user->status === Status::ACTIVE, 403);

        $restaurantId = $request->header('X-Restaurant-Id');
        if ($restaurantId === null) {
            abort_unless($this->access->allowsLegacy($user), 403, 'Select a restaurant to continue.');
            $this->context->legacyAdmin = true;

            return;
        }

        abort_unless(ctype_digit($restaurantId), 403);
        $membership = $user->restaurantMemberships()->with(['restaurant', 'role'])
            ->where('restaurant_id', $restaurantId)->where('role_id', '!=', Role::CUSTOMER)->first();
        abort_unless($membership, 403, 'You do not have access to this restaurant.');

        $this->context->restaurant = $membership->restaurant;
        $this->context->membership = $membership;
        $branchId = $request->header('X-Branch-Id');
        $branches = $this->access->branches($membership);
        if ($branchId !== null) {
            abort_unless(ctype_digit($branchId) && $branches->whereKey($branchId)->exists(), 403, 'This branch is unavailable.');
            $this->context->branchId = (int) $branchId;
        } else {
            $saved = DefaultAccess::where('user_id', $user->id)->where('name', 'branch_id')->value('default_id');
            $this->context->branchId = (clone $branches)->whereKey($saved)->value('id') ?? $branches->oldest('id')->value('id');
        }
    }

    private function resolveTable(Request $request): void
    {
        $slug = $request->header('X-Dining-Table') ?? $request->route('frontendDiningTable');
        if (!$slug && preg_match('#^(?:menu|search|checkout|table-order|page)/([^/]+)#', $request->path(), $parts)) {
            $slug = $parts[1];
        }
        if (!$slug) {
            return;
        }

        $table = DB::table('dining_tables')->where('slug', $slug)->where('status', Status::ACTIVE)->first();
        if (!$table?->restaurant_id) {
            return;
        }

        $branch = DB::table('branches')->where('id', $table->branch_id)->where('restaurant_id', $table->restaurant_id)
            ->where('status', Status::ACTIVE)->whereNull('archived_at')->exists();
        abort_unless($branch, 404);
        $this->context->restaurant = Restaurant::findOrFail($table->restaurant_id);
        $this->context->branchId = $table->branch_id;
        $this->context->tableId = $table->id;
    }
}
