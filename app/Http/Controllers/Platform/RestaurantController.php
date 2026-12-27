<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Enums\Enforcement;
use App\Models\Restaurant;
use App\Platform\RestaurantAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RestaurantController extends PlatformController
{
    public function __construct(private RestaurantAdministration $restaurants) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->restaurants->search($request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'plan' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', Rule::in(['trialing', 'active', 'grace', 'expired', 'none', 'suspended'])],
        ])));
    }

    public function show(Restaurant $restaurant): JsonResponse
    {
        return response()->json($this->restaurants->details($restaurant));
    }

    public function suspend(Request $request, Restaurant $restaurant): JsonResponse
    {
        $contact = $request->validate(['support_contact' => ['nullable', 'string', 'max:190']])['support_contact'] ?? null;
        $this->restaurants->suspend($restaurant, $this->reason($request), $contact);

        return response()->json(['message' => 'Restaurant suspended.']);
    }

    public function restore(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->restaurants->restore($restaurant, $this->reason($request));

        return response()->json(['message' => 'Restaurant restored.']);
    }

    public function enforcement(Request $request, Restaurant $restaurant): JsonResponse
    {
        $mode = $request->validate(['enforcement' => ['required', Rule::enum(Enforcement::class)]])['enforcement'];
        $this->restaurants->setEnforcement($restaurant, Enforcement::from($mode), $this->reason($request));

        return response()->json(['message' => 'Enforcement updated.']);
    }

    public function onlinePayments(Request $request, Restaurant $restaurant): JsonResponse
    {
        $approved = (bool) $request->validate(['approved' => ['required', 'boolean']])['approved'];
        $this->restaurants->approveOnlinePayments($restaurant, $approved, $this->reason($request));

        return response()->json(['message' => $approved ? 'Online payments approved.' : 'Approval removed.']);
    }
}
