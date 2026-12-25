<?php

namespace App\Http\Requests;

use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderStatusRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {

        return [
            'status' => ['required', 'integer', Rule::in([
                OrderStatus::PENDING, OrderStatus::ACCEPT, OrderStatus::PREPARING, OrderStatus::PREPARED,
                OrderStatus::OUT_FOR_DELIVERY, OrderStatus::DELIVERED, OrderStatus::CANCELED,
                OrderStatus::REJECTED, OrderStatus::RETURNED,
            ])],
        ];
    }
}
