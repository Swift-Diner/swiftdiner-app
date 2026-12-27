<?php

namespace App\Billing\Subscriptions;

use App\Billing\Contracts\BillingProvider;
use App\Billing\Provider\ProviderException;
use App\Billing\Provider\ProviderRefund;
use App\Models\Billing\BillingInvoice;
use App\Models\Billing\BillingRefund;
use Illuminate\Support\Facades\DB;

class RefundService
{
    /** Statuses that no longer hold back money from the refundable amount. */
    private const RELEASED = [BillingRefund::FAILED];

    public function __construct(private BillingProvider $provider, private RestaurantBillingLock $lock) {}

    public function request(BillingInvoice $invoice, int $amount, int $actorId, string $reason): BillingRefund
    {
        return $this->lock->run($invoice->restaurant_id, function () use ($invoice, $amount, $actorId, $reason) {
            $refund = DB::transaction(function () use ($invoice, $amount, $actorId, $reason) {
                $invoice = BillingInvoice::lockForUpdate()->findOrFail($invoice->id);
                $held = (int) $invoice->refunds()->whereNotIn('status', self::RELEASED)->sum('amount');
                if (!$invoice->provider_reference || $amount < 1 || $amount > $invoice->amount - $held) {
                    throw new BillingRefusal('The refund is larger than the amount still refundable on this invoice.', 'refund_too_large',
                        ['refundable' => max(0, $invoice->amount - $held)]);
                }

                return $invoice->refunds()->create([
                    'restaurant_id' => $invoice->restaurant_id, 'amount' => $amount, 'currency' => $invoice->currency,
                    'status' => BillingRefund::REQUESTED, 'requested_by' => $actorId, 'reason' => $reason,
                ]);
            });

            try {
                $result = $this->provider->refund($invoice->provider_reference, $amount, $invoice->currency, 'SwiftDinner refund '.$refund->id);
            } catch (ProviderException $exception) {
                // After a timeout the refund may exist, so it stays reserved until sync() finds out.
                if (!$exception->temporary) {
                    $refund->update(['status' => BillingRefund::FAILED]);
                }
                throw $exception;
            }
            $refund->update(['status' => $result->status, 'provider_refund_id' => $result->id]);
            $this->updateTotal($invoice);

            return $refund;
        });
    }

    /** Copies refund states from the provider, including refunds made in its dashboard. */
    public function sync(BillingInvoice $invoice): void
    {
        $this->lock->run($invoice->restaurant_id, function () use ($invoice) {
            $payment = $this->provider->transaction($invoice->provider_reference);
            if (!$payment) {
                return;
            }
            $remote = $this->provider->refundsFor($payment->id);
            foreach ($remote as $item) {
                $this->save($invoice, $item);
            }
            // A request that never reached the provider releases its reservation.
            $invoice->refunds()->where('status', BillingRefund::REQUESTED)->whereNull('provider_refund_id')
                ->where('created_at', '<', now()->subHour())->update(['status' => BillingRefund::FAILED]);
            $this->updateTotal($invoice);
        });
    }

    private function save(BillingInvoice $invoice, ProviderRefund $item): void
    {
        $refund = $invoice->refunds()->where('provider_refund_id', $item->id)->first()
            ?? $invoice->refunds()->whereNull('provider_refund_id')->where('amount', $item->amount)->where('status', BillingRefund::REQUESTED)->first()
            ?? $invoice->refunds()->make(['restaurant_id' => $invoice->restaurant_id, 'reason' => 'Refunded with the payment provider.']);
        $refund->fill(['provider_refund_id' => $item->id, 'status' => $item->status, 'amount' => $item->amount, 'currency' => $item->currency])->save();
    }

    private function updateTotal(BillingInvoice $invoice): void
    {
        $refunded = (int) $invoice->refunds()->where('status', BillingRefund::PROCESSED)->sum('amount');
        $invoice->update([
            'refunded_amount' => $refunded,
            'status' => $refunded >= $invoice->amount ? BillingInvoice::REFUNDED : BillingInvoice::PAID,
        ]);
    }
}
