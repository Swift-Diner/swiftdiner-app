<?php

namespace App\Billing\Orders;

use App\Tenancy\RestaurantContext;
use Illuminate\Http\Request;

/** Identifies one attempt to place an order: who sent it, the client's key, and what it contained. */
final readonly class OrderSubmissionKey
{
    private function __construct(public int $restaurantId, public string $scope, public string $key, public string $fingerprint) {}

    /** The context is already verified, so a key can only reach orders from the same table or staff member. */
    public static function from(Request $request, RestaurantContext $context, bool $pos): self
    {
        $key = (string) $request->header('Idempotency-Key');
        if (!preg_match('/\A[A-Za-z0-9_-]{16,100}\z/', $key)) {
            throw OrderSubmissionRefused::missingKey();
        }
        $fields = $pos
            ? ['branch_id', 'order_type', 'dining_table_id', 'customer_id', 'discount', 'token', 'pos_payment_method', 'pos_payment_note', 'pos_received_amount']
            : ['branch_id'];
        $content = array_map(fn ($value) => $value === null ? null : (string) $value, $request->only($fields));
        $content['items'] = self::normalise(json_decode((string) $request->input('items'), true));

        return new self(
            $context->id(),
            $pos ? 'staff:'.$context->membership->user_id : 'table:'.$context->tableId,
            $key,
            hash('sha256', json_encode(self::normalise($content))),
        );
    }

    /** Key order does not matter, item order does. */
    private static function normalise(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::normalise(...), $value);
    }
}
