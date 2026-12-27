<?php

namespace App\Billing\Events;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Enums\EventStatus;
use App\Billing\Provider\ProviderException;
use App\Billing\Subscriptions\CheckoutService;
use App\Billing\Subscriptions\ProviderSync;
use App\Billing\Subscriptions\RefundService;
use App\Billing\Subscriptions\RenewalRecorder;
use App\Billing\Subscriptions\RestaurantBillingLock;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\BillingCheckout;
use App\Models\Billing\BillingEvent;
use App\Models\Billing\BillingInvoice;
use Illuminate\Support\Str;
use Throwable;

/**
 * Handles one stored event. The payload is only used to find the restaurant. Amounts and states
 * are always read back from the provider.
 */
class EventProcessor
{
    public function __construct(
        private BillingProvider $provider,
        private CheckoutService $checkouts,
        private RenewalRecorder $renewals,
        private ProviderSync $sync,
        private RefundService $refunds,
        private RestaurantBillingLock $lock,
    ) {}

    public function process(int $eventId): void
    {
        // Claiming with one statement keeps two workers from handling the same event together.
        $claimed = BillingEvent::whereKey($eventId)->where(fn ($query) => $query
            ->whereIn('status', [EventStatus::Received, EventStatus::Failed, EventStatus::Unmatched])
            ->orWhere(fn ($stuck) => $stuck->where('status', EventStatus::Processing)->where('processing_at', '<', now()->subMinutes(10))))
            ->increment('attempts', 1, ['status' => EventStatus::Processing->value, 'processing_at' => now()]);
        if (!$claimed) {
            return;
        }

        $event = BillingEvent::findOrFail($eventId);
        try {
            [$status, $restaurantId, $outcome] = $this->handle($event->type, $event->payload['data']);
        } catch (Throwable $exception) {
            report($exception);
            $event->update([
                'status' => EventStatus::Failed,
                'outcome' => $exception instanceof ProviderException ? Str::limit($exception->getMessage(), 480) : 'Failed with '.class_basename($exception).'.',
            ]);

            return;
        }
        $event->update([
            'status' => $status, 'restaurant_id' => $restaurantId, 'outcome' => $outcome,
            'processed_at' => $status === EventStatus::Processed ? now() : null,
        ]);
    }

    /** @return array{EventStatus, ?int, string} */
    private function handle(string $type, array $data): array
    {
        return match (true) {
            $type === 'charge.success' => $this->charge($data['reference'] ?? null, $data),
            $type === 'invoice.update' && isset($data['transaction']['reference']) => $this->charge($data['transaction']['reference'], $data),
            str_starts_with($type, 'subscription.'), str_starts_with($type, 'invoice.') => $this->subscription($data),
            str_starts_with($type, 'refund.') => $this->refund($data),
            default => [EventStatus::Processed, null, 'No action is needed for this event.'],
        };
    }

    private function charge(mixed $reference, array $data): array
    {
        if (!is_string($reference) || $reference === '') {
            return [EventStatus::Unmatched, null, 'The event has no payment reference.'];
        }
        if ($checkout = BillingCheckout::where('reference', $reference)->first()) {
            $checkout = $this->checkouts->confirm($checkout);

            return [EventStatus::Processed, $checkout->restaurant_id, 'Checkout is '.$checkout->status->value.'.'];
        }
        if (!$account = $this->account($data)) {
            return [EventStatus::Unmatched, null, 'No restaurant uses this payment customer.'];
        }

        return $this->lock->run($account->restaurant_id, function () use ($account, $reference) {
            $payment = $this->provider->transaction($reference);
            if (!$payment?->succeeded()) {
                return [EventStatus::Processed, $account->restaurant_id, 'The payment has not succeeded.'];
            }
            if ($payment->customerCode !== $account->provider_customer_code) {
                return [EventStatus::Unmatched, $account->restaurant_id, 'The payment belongs to a different customer.'];
            }
            $problem = $this->renewals->record($account->restaurant_id, $payment);
            $this->sync->sync($account->restaurant_id);

            return $problem ? [EventStatus::Unmatched, $account->restaurant_id, $problem]
                : [EventStatus::Processed, $account->restaurant_id, 'The payment is recorded.'];
        });
    }

    private function subscription(array $data): array
    {
        if (!$account = $this->account($data)) {
            return [EventStatus::Unmatched, null, 'No restaurant uses this payment customer.'];
        }
        $this->sync->sync($account->restaurant_id);

        return [EventStatus::Processed, $account->restaurant_id, 'The subscription matches the provider.'];
    }

    private function refund(array $data): array
    {
        $reference = $data['transaction_reference'] ?? $data['transaction']['reference'] ?? null;
        $invoice = is_string($reference) ? BillingInvoice::where('provider_reference', $reference)->first() : null;
        if (!$invoice) {
            return [EventStatus::Unmatched, null, 'No invoice has this payment reference.'];
        }
        $this->refunds->sync($invoice);

        return [EventStatus::Processed, $invoice->restaurant_id, 'Refunds match the provider.'];
    }

    /** Both columns are unique, so an event can never reach more than one restaurant. */
    private function account(array $data): ?BillingAccount
    {
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $code = $customer['customer_code'] ?? null;
        $email = $customer['email'] ?? null;

        return (is_string($code) ? BillingAccount::where('provider_customer_code', $code)->first() : null)
            ?? (is_string($email) ? BillingAccount::whereNull('provider_customer_code')->where('provider_email', Str::lower($email))->first() : null);
    }
}
