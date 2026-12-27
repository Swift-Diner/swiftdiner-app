<?php

namespace App\Billing\Events;

use App\Billing\Enums\EventStatus;
use App\Models\Billing\BillingEvent;

/** Stores each verified delivery once, before it is acknowledged. */
class EventInbox
{
    public function store(string $body): ?BillingEvent
    {
        $payload = json_decode($body, true);
        if (!is_array($payload) || !is_string($payload['event'] ?? null) || !is_array($payload['data'] ?? null)) {
            return null;
        }
        $id = $payload['id'] ?? null;

        return BillingEvent::createOrFirst(
            ['dedupe_key' => is_string($id) && $id !== '' ? 'id:'.substr($id, 0, 90) : 'sha256:'.hash('sha256', $body)],
            [
                'type' => substr($payload['event'], 0, 100), 'payload' => $payload, 'status' => EventStatus::Received,
                'reference' => $this->reference($payload['data']),
            ],
        );
    }

    private function reference(array $data): ?string
    {
        $reference = $data['reference'] ?? $data['transaction_reference'] ?? $data['transaction']['reference']
            ?? $data['subscription_code'] ?? $data['subscription']['subscription_code'] ?? null;

        return is_string($reference) ? substr($reference, 0, 100) : null;
    }
}
