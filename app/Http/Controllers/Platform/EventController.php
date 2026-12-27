<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Enums\EventStatus;
use App\Models\Billing\BillingEvent;
use App\Platform\SubscriptionAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Shows how events were handled. The provider's payload stays encrypted and is never returned. */
class EventController extends PlatformController
{
    /** Events that a person has to look at. The overview counts the same ones. */
    private const UNRESOLVED = 'unresolved';

    private const FIELDS = ['id', 'type', 'status', 'attempts', 'restaurant_id', 'reference', 'outcome', 'created_at', 'processed_at'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([self::UNRESOLVED, ...array_column(EventStatus::cases(), 'value')])], 'restaurant_id' => ['nullable', 'integer'],
        ]);

        return response()->json(BillingEvent::select(self::FIELDS)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query
                ->whereIn('status', $status === self::UNRESOLVED ? [EventStatus::Failed, EventStatus::Unmatched] : [$status]))
            ->when($filters['restaurant_id'] ?? null, fn ($query, $id) => $query->where('restaurant_id', $id))
            ->orderByDesc('id')->paginate(25));
    }

    public function retry(Request $request, BillingEvent $event, SubscriptionAdministration $subscriptions): JsonResponse
    {
        return response()->json($subscriptions->retryEvent($event, $this->reason($request))->only(self::FIELDS));
    }
}
