<?php

namespace App\Billing\Paystack;

use App\Billing\Provider\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Sends authenticated requests with SwiftDinner's own billing key and unwraps Paystack's envelope. */
class PaystackClient
{
    public function isConfigured(): bool
    {
        return filled(config('billing.paystack.secret_key'));
    }

    /** Null means Paystack answered that the record does not exist. */
    public function get(string $path, array $query = []): ?array
    {
        // Reads are safe to repeat. Writes are not, so post() makes a single attempt.
        return $this->unwrap(fn () => $this->request()->retry(2, 250, throw: false)->get($path, $query), $path);
    }

    public function post(string $path, array $body): array
    {
        return $this->unwrap(fn () => $this->request()->post($path, $body), $path) ?? throw new ProviderException('Paystack did not find the record.', temporary: false);
    }

    private function request(): PendingRequest
    {
        if (!$this->isConfigured()) {
            throw ProviderException::notConfigured();
        }

        return Http::baseUrl(config('billing.paystack.url'))->withToken(config('billing.paystack.secret_key'))
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(15);
    }

    private function unwrap(callable $send, string $path): ?array
    {
        try {
            /** @var Response $response */
            $response = $send();
        } catch (ConnectionException $exception) {
            throw new ProviderException('Paystack could not be reached.', previous: $exception);
        }

        $notFound = $response->status() === 404
            || ($response->status() === 400 && in_array($response->json('code'), ['transaction_not_found', 'not_found'], true));
        if ($notFound) {
            return null;
        }
        if (!$response->successful() || $response->json('status') !== true) {
            // Only the operation and Paystack's error code are kept. Response bodies can hold customer details.
            $code = preg_replace('/[^a-z0-9_\- ]/i', '', (string) $response->json('code', 'unknown'));
            throw new ProviderException(
                'Paystack returned '.$response->status().' ('.$code.') for '.strtok(ltrim($path, '/'), '/').'.',
                temporary: $response->serverError() || $response->status() === 429,
            );
        }

        return (array) $response->json('data', []);
    }
}
