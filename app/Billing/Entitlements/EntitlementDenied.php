<?php

namespace App\Billing\Entitlements;

use App\Billing\Enums\Feature;
use App\Billing\Enums\Limit;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A refusal that clients can act on. It is an HTTP exception so that existing controllers which
 * flatten errors let it through unchanged.
 */
final class EntitlementDenied extends RuntimeException implements HttpExceptionInterface
{
    private bool $public = false;

    private function __construct(
        string $message,
        public readonly string $denial,
        public readonly ?string $key = null,
        public readonly ?int $allowed = null,
        public readonly ?int $used = null,
        public readonly ?int $requested = null,
        public readonly ?CarbonInterface $resetsAt = null,
        public readonly string $action = 'upgrade',
        public readonly ?string $contact = null,
    ) {
        parent::__construct($message);
    }

    public static function feature(Feature $feature): self
    {
        return new self($feature->label().' is not included in this restaurant\'s plan.', 'feature_unavailable', $feature->value);
    }

    public static function inactive(string $key): self
    {
        return new self('This restaurant needs an active plan to continue. Existing orders and records stay available.',
            'subscription_required', $key, action: 'choose_plan');
    }

    public static function limit(Limit $limit, int $allowed, int $used, int $requested, ?CarbonInterface $resetsAt = null): self
    {
        $message = $limit === Limit::MonthlyOrders
            ? "This restaurant has used all {$allowed} new orders for this month."
            : "{$limit->label()}: your plan includes {$allowed}, {$used} are in use, and this change needs {$requested} more.";

        return new self($message, 'limit_reached', $limit->value, $allowed, $used, $requested, $resetsAt);
    }

    public static function suspended(string $key, ?string $contact): self
    {
        return new self('This restaurant is suspended. Existing orders can still be completed.'.($contact ? " Contact {$contact}." : ''),
            'restaurant_suspended', $key, action: 'contact_support', contact: $contact);
    }

    /** Guests learn that ordering is paused and nothing about the restaurant's plan. */
    public function forPublic(): self
    {
        $this->public = true;
        $this->message = 'This restaurant is not taking new online orders right now. Please order with a member of staff.';

        return $this;
    }

    public function getStatusCode(): int
    {
        return 403;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function report(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return array_filter([
            'denial' => $this->denial, 'key' => $this->key, 'allowed' => $this->allowed,
            'used' => $this->used, 'requested' => $this->requested,
        ], fn ($value) => $value !== null);
    }

    public function render(): JsonResponse
    {
        $body = ['status' => false, 'message' => $this->getMessage()];
        if ($this->public) {
            return response()->json($body + ['code' => 'ordering_unavailable'], 403);
        }

        return response()->json($body + [
            'code' => $this->denial, 'key' => $this->key, 'allowed' => $this->allowed, 'used' => $this->used,
            'requested' => $this->requested, 'resets_at' => $this->resetsAt?->toIso8601String(),
            'action' => $this->action, 'contact' => $this->contact,
        ], 403);
    }
}
