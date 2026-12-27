<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Enums\Feature;
use App\Billing\Enums\Limit;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\EntitlementOverride;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Restaurant;
use App\Platform\SubscriptionAdministration;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends PlatformController
{
    public function __construct(private SubscriptionAdministration $subscriptions) {}

    public function extendTrial(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->subscriptions->extendTrial($restaurant, $this->until($request, 'ends_at', 90), $this->reason($request));

        return response()->json(['message' => 'Trial extended.']);
    }

    public function assign(Request $request, Restaurant $restaurant): JsonResponse
    {
        $plan = Plan::whereNull('retired_at')->where('code', $request->validate(['plan' => ['required', 'string']])['plan'])->firstOrFail();
        $this->subscriptions->assign($restaurant, $plan, $this->until($request, 'ends_at', 366), $this->reason($request));

        return response()->json(['message' => 'Plan assigned.']);
    }

    public function change(Request $request, Restaurant $restaurant): JsonResponse
    {
        $price = PlanPrice::findOrFail($request->validate(['price_id' => ['required', 'integer']])['price_id']);
        $change = $this->subscriptions->scheduleChange($restaurant, $price, $this->reason($request));

        return response()->json(['message' => 'Change scheduled for '.$change->effective_at->toFormattedDateString().'.']);
    }

    public function cancel(Request $request, Restaurant $restaurant): JsonResponse
    {
        $change = $this->subscriptions->cancel($restaurant, $this->reason($request));

        return response()->json(['message' => 'Cancellation scheduled for '.$change->effective_at->toFormattedDateString().'.']);
    }

    public function undo(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->subscriptions->undoChange($restaurant, $this->reason($request));

        return response()->json(['message' => 'The scheduled change was undone.']);
    }

    public function refresh(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->subscriptions->refresh($restaurant, $this->reason($request));

        return response()->json(['message' => 'Billing state refreshed from Paystack.']);
    }

    public function refund(Request $request, BillingInvoice $invoice): JsonResponse
    {
        $amount = (int) $request->validate(['amount' => ['required', 'integer', 'min:1']])['amount'];
        $refund = $this->subscriptions->refund($invoice, $amount, $this->reason($request));

        return response()->json(['message' => 'Refund '.$refund->status.'.'], 201);
    }

    public function grantOverride(Request $request, Restaurant $restaurant): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in([EntitlementOverride::FEATURE, EntitlementOverride::LIMIT])]]);
        $isFeature = $data['kind'] === EntitlementOverride::FEATURE;
        $data += $request->validate([
            'key' => ['required', Rule::enum($isFeature ? Feature::class : Limit::class)],
            'value' => ['required', 'integer', 'min:0', 'max:'.($isFeature ? 1 : 10000000)],
        ]);
        $override = $this->subscriptions->grantOverride($restaurant, $data['kind'], $data['key'], (int) $data['value'], $this->until($request, 'expires_at', 366), $this->reason($request));

        return response()->json(['id' => $override->id, 'message' => 'Override granted.'], 201);
    }

    public function revokeOverride(Request $request, EntitlementOverride $override): JsonResponse
    {
        $this->subscriptions->revokeOverride($override, $this->reason($request));

        return response()->json(['message' => 'Override revoked.']);
    }

    public function correctUsage(Request $request, Restaurant $restaurant): JsonResponse
    {
        $used = (int) $request->validate(['used' => ['required', 'integer', 'min:0', 'max:10000000']])['used'];
        $this->subscriptions->correctUsage($restaurant, $used, $this->reason($request));

        return response()->json(['message' => 'Usage corrected.']);
    }

    /** Fixed-term access always has an end within a sensible range. */
    private function until(Request $request, string $field, int $maxDays): CarbonImmutable
    {
        $value = $request->validate([$field => ['required', 'date', 'after:now', 'before:'.now()->addDays($maxDays + 1)->toIso8601String()]])[$field];

        return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
    }
}
