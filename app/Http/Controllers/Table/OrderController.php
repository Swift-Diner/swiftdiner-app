<?php

namespace App\Http\Controllers\Table;


use App\Http\Controllers\Controller;
use App\Http\Requests\TableOrderRequest;
use App\Models\FrontendOrder;
use App\Models\Order;
use Exception;
use App\Services\OrderService;
use App\Http\Resources\OrderDetailsResource;
use App\Tenancy\RestaurantContext;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;


class OrderController extends Controller
{
    private OrderService $orderService;

    public function __construct(OrderService $order)
    {
        $this->orderService = $order;
    }

    public function store(TableOrderRequest $request): \Illuminate\Http\Response|OrderDetailsResource|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            $order = $this->orderService->tableOrderStore($request);
            $resource = new OrderDetailsResource($order);
            if (app(RestaurantContext::class)->id()) {
                $resource->additional(['receipt_token' => $order->guest_receipt_token]);
            }

            return $resource;
        } catch (ValidationException | HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function show(FrontendOrder $frontendOrder): \Illuminate\Http\Response|OrderDetailsResource|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        if ($context = app(RestaurantContext::class)->restaurant) {
            abort_unless(app(RestaurantContext::class)->tableId === (int) $frontendOrder->dining_table_id
                && $frontendOrder->guest_receipt_token && hash_equals($frontendOrder->guest_receipt_token, (string) request()->header('X-Receipt-Token')), 404);
        }

        try {
            return new OrderDetailsResource($frontendOrder);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
