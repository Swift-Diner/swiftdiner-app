<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Enums\CheckoutStatus;
use App\Billing\Enums\SubscriptionSource;
use App\Models\Billing\BillingInvoice;
use App\Platform\BillingDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BillingDirectoryController extends PlatformController
{
    private const SEARCH = ['nullable', 'string', 'max:100'];

    public function __construct(private BillingDirectory $directory) {}

    public function subscriptions(Request $request): JsonResponse
    {
        return response()->json($this->directory->subscriptions($request->validate([
            'search' => self::SEARCH, 'plan' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', Rule::in(['trialing', 'active', 'grace', 'expired'])],
            'source' => ['nullable', Rule::enum(SubscriptionSource::class)], 'focus' => ['nullable', Rule::in(BillingDirectory::FOCUS)],
        ])));
    }

    public function invoices(Request $request): JsonResponse
    {
        return response()->json($this->directory->invoices($request->validate([
            'search' => self::SEARCH, 'status' => ['nullable', Rule::in([BillingInvoice::PAID, BillingInvoice::REFUNDED])],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ])));
    }

    public function checkouts(Request $request): JsonResponse
    {
        return response()->json($this->directory->checkouts($request->validate([
            'search' => self::SEARCH, 'status' => ['nullable', Rule::enum(CheckoutStatus::class)],
        ])));
    }
}
