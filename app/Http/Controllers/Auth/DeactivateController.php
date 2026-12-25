<?php

namespace App\Http\Controllers\Auth;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Exception;


class DeactivateController extends Controller
{

    function deleteAccount(Request $request): \Illuminate\Http\Response|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            if ($request->user()->restaurantMemberships()->where('role_id', '!=', Role::CUSTOMER)->exists()) {
                throw new Exception('Transfer ownership or leave your restaurants before deleting your account.', 422);
            }

            $checkOrder = Order::withoutGlobalScopes()->where('user_id', $request->user()->id)
                ->whereNotIn('status', [OrderStatus::DELIVERED, OrderStatus::CANCELED, OrderStatus::REJECTED, OrderStatus::RETURNED])->exists();
            if ($checkOrder) {
                throw new Exception(trans('all.message.account_not_delete'), 422);
            } else {
                $request->user()->addresses()->delete();
                $request->user()->delete();
                session()->flush();
                $request->user()->currentAccessToken()->delete();
                return response(['status' => true, 'message' => trans("all.message.account_delete_success")]);
            }
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
