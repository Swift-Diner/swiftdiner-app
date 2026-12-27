<?php

namespace App\Billing\Orders;

use App\Billing\Entitlements\EntitlementDenied;
use App\Billing\Entitlements\EntitlementService;
use App\Models\Billing\OrderSubmission;
use App\Models\Order;
use App\Models\Restaurant;
use Closure;
use Illuminate\Support\Facades\DB;

/** Creates each submitted order once, and counts it in the same transaction. */
class OrderIntake
{
    public function __construct(private EntitlementService $entitlements) {}

    /** The order an earlier attempt created, or null for a new submission. */
    public function existing(OrderSubmissionKey $submission): ?Order
    {
        $saved = OrderSubmission::where([
            'restaurant_id' => $submission->restaurantId, 'scope' => $submission->scope, 'submission_key' => $submission->key,
        ])->first();
        if (!$saved) {
            return null;
        }
        if (!hash_equals($saved->fingerprint, $submission->fingerprint)) {
            throw OrderSubmissionRefused::conflict();
        }

        return Order::where('restaurant_id', $submission->restaurantId)->find($saved->order_id)
            ?? throw OrderSubmissionRefused::conflict();
    }

    /** @param  Closure(): Order  $create */
    public function place(OrderSubmissionKey $submission, bool $pos, Closure $create): Order
    {
        try {
            return DB::transaction(function () use ($submission, $pos, $create) {
                Restaurant::lockForUpdate()->findOrFail($submission->restaurantId);
                // A simultaneous copy may have finished while this one waited for the lock.
                if ($order = $this->existing($submission)) {
                    return $order;
                }
                $this->entitlements->reserveOrder($submission->restaurantId, $pos);
                $order = $create();
                OrderSubmission::create([
                    'restaurant_id' => $submission->restaurantId, 'scope' => $submission->scope,
                    'submission_key' => $submission->key, 'fingerprint' => $submission->fingerprint, 'order_id' => $order->id,
                ]);

                return $order;
            });
        } catch (EntitlementDenied $denial) {
            throw $pos ? $denial : $denial->forPublic();
        }
    }
}
