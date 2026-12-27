<?php

namespace App\Http\Controllers\Billing;

use App\Billing\Enums\EventStatus;
use App\Billing\Events\EventInbox;
use App\Billing\Events\ProcessBillingEvent;
use App\Billing\Paystack\PaystackSignature;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaystackWebhookController extends Controller
{
    public function __invoke(Request $request, PaystackSignature $signature, EventInbox $inbox): Response
    {
        $body = $request->getContent();
        if (!$signature->isValid($body, $request->header('Paystack-Signature'), $request->header('x-paystack-signature'))) {
            return response('', 401);
        }

        // The event is saved before Paystack is told that it arrived.
        $event = $inbox->store($body);
        if ($event && $event->status !== EventStatus::Processed) {
            ProcessBillingEvent::dispatch($event->id);
        }

        return response('', 200);
    }
}
