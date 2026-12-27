<?php

namespace App\Billing\Subscriptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A billing request that does not fit the restaurant's current state. */
class BillingRefusal extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'billing_conflict', public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function notPayable(): self
    {
        return new self('Online payment is not set up for this plan yet. Nothing was charged.', 'payment_not_ready');
    }

    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['status' => false, 'code' => $this->reason, 'message' => $this->getMessage()] + $this->details, 409);
    }
}
