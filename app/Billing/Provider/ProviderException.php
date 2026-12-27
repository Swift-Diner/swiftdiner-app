<?php

namespace App\Billing\Provider;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/** The payment provider refused a request or could not be reached. */
class ProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = true, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function notConfigured(): self
    {
        return new self('Subscription billing has no Paystack credentials.', temporary: false);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'status' => false, 'code' => 'billing_provider_unavailable', 'action' => 'retry',
            'message' => 'The payment service did not respond as expected. Your current access has not changed. Please try again shortly.',
        ], 503);
    }
}
