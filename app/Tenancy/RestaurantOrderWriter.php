<?php

namespace App\Tenancy;

use App\Billing\Orders\OrderIntake;
use App\Billing\Orders\OrderSubmissionKey;
use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\PosPaymentMethod;
use App\Enums\Role;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\TaxType;
use App\Events\SendOrderGotMail;
use App\Events\SendOrderGotPush;
use App\Events\SendOrderGotSms;
use App\Libraries\AppLibrary;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Order;
use App\Models\Tax;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RestaurantOrderWriter
{
    public function __construct(private RestaurantContext $context, private OrderIntake $intake) {}

    public function create(Request $request, bool $pos): Order
    {
        $branchId = $this->context->branchId;
        abort_unless($branchId && ($pos || $this->context->tableId), 422, 'Choose an active branch and table.');
        abort_unless((int) $request->branch_id === $branchId, 422, 'The order must use the selected branch.');

        // A retry returns the first order, even if the menu, plan, or remaining allowance changed since.
        $submission = OrderSubmissionKey::from($request, $this->context, $pos);
        if ($existing = $this->intake->existing($submission)) {
            return $existing;
        }

        $type = $pos ? (int) $request->order_type : OrderType::DINING_TABLE;
        abort_if($pos && !in_array($type, [OrderType::POS, OrderType::DINING_TABLE, OrderType::TAKEAWAY], true), 422);
        $tableId = $pos ? $request->dining_table_id : $this->context->tableId;
        if ($type === OrderType::DINING_TABLE) {
            abort_unless($tableId && DiningTable::where('branch_id', $branchId)->where('status', Status::ACTIVE)->find($tableId), 422);
        }

        $customerId = $pos ? $request->customer_id : $this->context->restaurant->guest_user_id;
        abort_unless(User::role(Role::CUSTOMER)->whereKey($customerId)->exists(), 422, 'Select a customer at this restaurant.');

        $data = Validator::make(['lines' => json_decode($request->items, true)], [
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'lines.*.instruction' => ['nullable', 'string', 'max:500'],
            'lines.*.item_variations' => ['sometimes', 'array', 'list', 'max:30'],
            'lines.*.item_variations.*.id' => ['required', 'integer'],
            'lines.*.item_extras' => ['sometimes', 'array', 'list', 'max:30'],
            'lines.*.item_extras.*.id' => ['required', 'integer'],
        ])->validate();
        $items = Item::with(['variations', 'extras', 'offer'])->where('status', Status::ACTIVE)
            ->whereIn('id', array_column($data['lines'], 'item_id'))->get()->keyBy('id');
        $taxes = Tax::whereIn('id', $items->pluck('tax_id'))->get()->keyBy('id');
        $lines = [];
        foreach ($data['lines'] as $line) {
            $item = $items->get($line['item_id']);
            if (!$item) {
                throw ValidationException::withMessages(['items' => 'An item is unavailable at this restaurant.']);
            }
            $lines[] = $this->priceLine($line, $item, $taxes->get($item->tax_id), $branchId);
        }

        $subtotal = array_sum(array_column($lines, 'total_price'));
        $discount = $pos ? (float) $request->discount : 0;
        abort_if($discount < 0 || $discount > $subtotal, 422, 'The discount exceeds the order subtotal.');
        $total = round($subtotal - $discount, 6);
        abort_if($pos && (int) $request->pos_payment_method === PosPaymentMethod::CASH
            && (float) $request->pos_received_amount < $total, 422, 'The received amount is below the order total.');

        return $this->intake->place($submission, $pos, function () use ($request, $pos, $type, $tableId, $branchId, $customerId, $lines, $subtotal, $discount, $total) {
            $minutes = (int) $this->context->site('site_food_preparation_time', 30);
            $localTime = now($this->context->restaurant->timezone);
            $order = Order::create([
                'branch_id' => $branchId, 'user_id' => $customerId, 'order_type' => $type,
                'dining_table_id' => $type === OrderType::DINING_TABLE ? $tableId : null,
                'order_datetime' => now(), 'preparation_time' => $minutes,
                'delivery_time' => $localTime->format('H:i').' - '.$localTime->copy()->addMinutes($minutes)->format('H:i'),
                'is_advance_order' => Ask::NO, 'subtotal' => $subtotal, 'discount' => $discount,
                'total_tax' => array_sum(array_column($lines, 'tax_amount')), 'total' => $total,
                'delivery_charge' => 0, 'source' => $pos ? Source::POS : Source::WEB,
                'status' => $pos ? OrderStatus::ACCEPT : OrderStatus::PENDING,
                'payment_status' => $pos ? PaymentStatus::PAID : PaymentStatus::UNPAID,
                'token' => $pos ? $request->token : null,
                'pos_payment_method' => $pos ? $request->pos_payment_method : null,
                'pos_payment_note' => $pos ? $request->pos_payment_note : null,
                'pos_received_amount' => $pos ? $request->pos_received_amount : null,
            ]);
            $order->forceFill([
                'order_serial_no' => now()->format('dmy').$order->id,
                'guest_receipt_token' => $pos ? null : Str::random(48),
            ])->save();
            $order->orderItems()->createMany($lines);
            if (!$pos) {
                $restaurant = $this->context->restaurant;
                DB::afterCommit(fn () => $this->context->forRestaurant($restaurant, function () use ($order) {
                    $event = ['order_id' => $order->id];
                    SendOrderGotMail::dispatch($event);
                    SendOrderGotSms::dispatch($event);
                    SendOrderGotPush::dispatch($event);
                }));
            }

            return $order;
        });
    }

    private function priceLine(array $line, Item $item, ?Tax $tax, int $branch): array
    {
        $variationIds = array_column($line['item_variations'] ?? [], 'id');
        $extraIds = array_column($line['item_extras'] ?? [], 'id');
        $variations = $item->variations->whereIn('id', $variationIds);
        $extras = $item->extras->whereIn('id', $extraIds)->where('status', Status::ACTIVE);
        if ($variations->count() !== count($variationIds) || $extras->count() !== count($extraIds)
            || $variations->pluck('item_attribute_id')->unique()->count() !== count($variationIds)) {
            throw ValidationException::withMessages(['items' => 'An option is unavailable for the selected item.']);
        }

        $offer = $item->offer->first(fn ($offer) => $offer->status === Status::ACTIVE
            && AppLibrary::isBetweenDate($offer->start_date, $offer->end_date));
        $price = (float) $item->price;
        $unitDiscount = $price * min(100, max(0, (float) ($offer?->amount ?? 0))) / 100;
        $variationTotal = $variations->sum('price');
        $extraTotal = $extras->sum('price');
        $total = round(($price - $unitDiscount + $variationTotal + $extraTotal) * $line['quantity'], 6);
        $taxAmount = $tax ? ($tax->type === TaxType::FIXED ? $tax->tax_rate : $total * $tax->tax_rate / 100) : 0;

        return [
            'item_id' => $item->id, 'branch_id' => $branch, 'quantity' => $line['quantity'],
            'price' => $price - $unitDiscount, 'discount' => $unitDiscount, 'total_price' => $total,
            'instruction' => $line['instruction'] ?? '',
            'item_variation_total' => $variationTotal, 'item_extra_total' => $extraTotal,
            'item_variations' => json_encode($variations->values()->map->only(['id', 'item_id', 'item_attribute_id', 'name'])),
            'item_extras' => json_encode($extras->values()->map->only(['id', 'item_id', 'name'])),
            'tax_name' => $tax?->name, 'tax_rate' => $tax?->tax_rate ?? 0,
            'tax_type' => $tax?->type ?? TaxType::FIXED, 'tax_amount' => $taxAmount,
        ];
    }
}
