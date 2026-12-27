<?php

namespace App\Http\Middleware;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\Feature;
use App\Tenancy\RestaurantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Lets a report cover every branch when the caller asks for it, may see them all, and the plan allows it. */
class ConsolidateReports
{
    public function __construct(private RestaurantContext $context, private EntitlementService $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        $restaurantId = $this->context->id();
        if ($restaurantId && $request->boolean('all_branches')) {
            abort_unless($this->seesEveryBranch(), 403, 'You need access to every branch for this report.');
            $this->entitlements->requireFeature($restaurantId, Feature::ConsolidatedReports);
            $this->context->branchId = null;
        }

        return $next($request);
    }

    private function seesEveryBranch(): bool
    {
        $membership = $this->context->membership;
        if ($membership->isOwner()) {
            return true;
        }
        $assigned = $membership->branches()->withoutGlobalScopes()->pluck('branches.id');

        return DB::table('branches')->where('restaurant_id', $membership->restaurant_id)
            ->whereNotIn('id', $assigned)->doesntExist();
    }
}
