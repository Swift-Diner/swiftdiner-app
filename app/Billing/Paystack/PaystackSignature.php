<?php

namespace App\Billing\Paystack;

/**
 * Checks Paystack's webhook signature against the raw request body.
 *
 * Endpoints with a signing secret send "Paystack-Signature: t=<unix>,v1=<key id>:<hmac>", signed over
 * "<t>.<body>". Integrations without one send "x-paystack-signature", signed over the body with the API key.
 */
class PaystackSignature
{
    public function isValid(string $body, ?string $signature, ?string $legacySignature): bool
    {
        $secret = (string) config('billing.paystack.webhook_secret');
        if ($secret !== '' && $signature !== null) {
            return $this->matchesSigned($body, $signature, $secret);
        }

        // Paystack asks integrations to keep accepting this header until every event carries the new one.
        // It has no timestamp, but a replayed body is dropped because each event is stored once.
        $key = (string) config('billing.paystack.secret_key');

        return $key !== '' && $legacySignature !== null && hash_equals(hash_hmac('sha512', $body, $key), strtolower($legacySignature));
    }

    private function matchesSigned(string $body, string $header, string $secret): bool
    {
        $timestamp = null;
        $candidates = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $candidates[] = strtolower(substr((string) strrchr(':'.$value, ':'), 1));
            }
        }
        if ($timestamp === null || !ctype_digit($timestamp)
            || abs(now()->getTimestamp() - (int) $timestamp) > config('billing.paystack.signature_tolerance')) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$body, $secret);
        $matched = false;
        foreach ($candidates as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }

        return $matched;
    }
}
