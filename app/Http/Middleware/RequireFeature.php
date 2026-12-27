<?php

namespace App\Http\Middleware;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\Feature;
use App\Tenancy\RestaurantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs after the role check, so staff without permission never learn what the plan includes. */
class RequireFeature
{
    public function __construct(private RestaurantContext $context, private EntitlementService $entitlements) {}

    public function handle(Request $request, Closure $next, string ...$features): Response
    {
        if ($restaurantId = $this->context->id()) {
            foreach ($features as $feature) {
                $this->entitlements->requireFeature($restaurantId, Feature::from($feature));
            }
        }

        return $next($request);
    }
}
