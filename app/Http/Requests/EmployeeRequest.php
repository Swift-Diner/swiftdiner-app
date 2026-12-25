<?php

namespace App\Http\Requests;

use App\Tenancy\RestaurantContext;

class EmployeeRequest extends RestaurantPersonRequest
{
    protected const USER_PARAMETER = 'employee';

    public function rules(): array
    {
        return parent::rules() + [
            'role_id' => ['required', app(RestaurantContext::class)->id() !== null ? 'integer' : 'numeric'],
        ];
    }

    public function messages(): array
    {
        return ['role_id.required' => 'The role field is required.'];
    }
}
