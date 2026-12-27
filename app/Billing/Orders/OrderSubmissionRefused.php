<?php

namespace App\Billing\Orders;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OrderSubmissionRefused extends RuntimeException implements HttpExceptionInterface
{
    private function __construct(string $message, private readonly string $reason, private readonly int $status)
    {
        parent::__construct($message);
    }

    public static function missingKey(): self
    {
        return new self('Refresh this page and send the order again.', 'idempotency_key_required', 422);
    }

    public static function conflict(): self
    {
        return new self('This order was already sent with different details. Review it and send it again.', 'idempotency_conflict', 409);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function render(): JsonResponse
    {
        return response()->json(['status' => false, 'code' => $this->reason, 'message' => $this->getMessage()], $this->status);
    }
}
