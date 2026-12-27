<?php

namespace App\Http\Controllers\Billing;

use App\Billing\Contracts\BillingProvider;
use App\Billing\RestaurantBillingView;
use App\Billing\Subscriptions\BillingAccounts;
use App\Billing\Subscriptions\BillingRefusal;
use App\Billing\Subscriptions\CheckoutService;
use App\Billing\Subscriptions\PlanChangeService;
use App\Enums\Role;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\PlanPrice;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every action checks the restaurant in the URL again. The selected restaurant header plays no part. */
class RestaurantBillingController extends Controller
{
    public function __construct(private RestaurantBillingView $view) {}

    public function show(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->authorizeStaff($request, $restaurant);
        $isOwner = $this->owns($request, $restaurant);

        return response()->json(['is_owner' => $isOwner] + ($isOwner ? $this->view->overview($restaurant) : $this->view->access($restaurant)));
    }

    public function plans(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);

        return response()->json(['restaurant_id' => $restaurant->id, 'plans' => $this->view->plans($restaurant)]);
    }

    public function quote(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);

        return response()->json(['restaurant_id' => $restaurant->id, 'quote' => $this->view->quote($restaurant, $this->price($request))]);
    }

    public function startTrial(Request $request, Restaurant $restaurant, BillingAccounts $accounts): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $trial = $accounts->startTrial($restaurant->id, $request->user());

        return response()->json(['message' => 'Your free trial has started.', 'ends_at' => $trial->trial_ends_at->toIso8601String()], 201);
    }

    public function checkout(Request $request, Restaurant $restaurant, CheckoutService $checkouts): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $amount = (int) $request->validate(['amount' => ['required', 'integer', 'min:1']])['amount'];
        $checkout = $checkouts->start($restaurant->id, $request->user(), $this->price($request), $amount);

        return response()->json(['reference' => $checkout->reference, 'url' => $checkout->authorization_url], 201);
    }

    /** The return page reads this. Only the provider's answer can complete a checkout. */
    public function checkoutStatus(Request $request, Restaurant $restaurant, string $reference, CheckoutService $checkouts): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $checkout = BillingCheckout::where('restaurant_id', $restaurant->id)->where('reference', $reference)->firstOrFail();
        $checkout = $checkouts->confirm($checkout);

        return response()->json([
            'restaurant_id' => $restaurant->id, 'restaurant_name' => $restaurant->name, 'reference' => $checkout->reference,
            'status' => $checkout->status->value, 'amount' => $checkout->amount, 'currency' => $checkout->currency,
            'plan' => $checkout->price->version->plan->name, 'price' => $checkout->price->summary(),
            'message' => $checkout->status->isSettled() ? null : $checkout->outcome,
        ]);
    }

    /** Return links only carry the reference, so this finds the restaurant among the caller's own. */
    public function locateCheckout(Request $request, string $reference): JsonResponse
    {
        $checkout = BillingCheckout::where('reference', $reference)
            ->whereHas('restaurant', fn ($restaurants) => $restaurants->where('owner_id', $request->user()->id))->firstOrFail();

        return response()->json(['restaurant_id' => $checkout->restaurant_id]);
    }

    public function change(Request $request, Restaurant $restaurant, PlanChangeService $changes): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);

        return response()->json(['change' => $this->view->change($changes->schedule($restaurant->id, $this->price($request), $request->user()->id))]);
    }

    public function cancel(Request $request, Restaurant $restaurant, PlanChangeService $changes): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return response()->json(['change' => $this->view->change($changes->cancel($restaurant->id, $request->user()->id, $reason))]);
    }

    public function resume(Request $request, Restaurant $restaurant, PlanChangeService $changes): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $changes->resume($restaurant->id);

        return response()->json(['message' => 'Your plan will renew as before.']);
    }

    public function managementLink(Request $request, Restaurant $restaurant, BillingProvider $provider): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $code = BillingAccount::where('restaurant_id', $restaurant->id)->firstOrFail()->currentSubscription?->provider_subscription_code;
        if (!$code) {
            throw new BillingRefusal('This restaurant has no recurring payment to manage.', 'no_subscription');
        }

        return response()->json(['url' => $provider->managementLink($code)]);
    }

    public function contact(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->authorizeOwner($request, $restaurant);
        $data = $request->validate(['name' => ['required', 'string', 'max:190'], 'email' => ['required', 'email', 'max:254']]);
        BillingAccount::where('restaurant_id', $restaurant->id)->firstOrFail()
            ->update(['contact_name' => $data['name'], 'contact_email' => $data['email'], 'contact_review_required_at' => null]);

        return response()->json(['message' => 'Billing contact saved.']);
    }

    private function price(Request $request): PlanPrice
    {
        return PlanPrice::with('version.plan')->findOrFail($request->validate(['price_id' => ['required', 'integer']])['price_id']);
    }

    private function authorizeStaff(Request $request, Restaurant $restaurant): void
    {
        abort_unless($request->user()->status === Status::ACTIVE, 403);
        // Somebody without access cannot tell this restaurant from one that does not exist.
        abort_unless($restaurant->memberships()->where('user_id', $request->user()->id)->where('role_id', '!=', Role::CUSTOMER)->exists(), 404);
    }

    private function authorizeOwner(Request $request, Restaurant $restaurant): void
    {
        $this->authorizeStaff($request, $restaurant);
        abort_unless($this->owns($request, $restaurant), 403, 'Only the restaurant owner can manage billing.');
    }

    private function owns(Request $request, Restaurant $restaurant): bool
    {
        return (int) $restaurant->owner_id === $request->user()->id;
    }
}
