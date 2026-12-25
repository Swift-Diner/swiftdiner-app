<?php

namespace App\Http\Requests;

use App\Rules\ValidPhone;
use App\Models\User;
use App\Tenancy\RestaurantContext;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

abstract class RestaurantPersonRequest extends FormRequest
{
    protected const USER_PARAMETER = '';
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
    public function rules()
    {
        $employee = $this->route(static::USER_PARAMETER);
        $employeeId = $employee instanceof User ? $employee->id : $employee;
        $tenant = app(RestaurantContext::class)->id() !== null;
        $emailRule = $tenant ? function ($attribute, $value, $fail) use ($employeeId) {
            if (DB::table('users')->whereRaw('LOWER(email) = ?', [Str::lower($value)])
                ->when($employeeId, fn ($query) => $query->where('id', '!=', $employeeId))->exists()) {
                $fail('An account already uses this email address.');
            }
        } : Rule::unique('users', 'email')->ignore($employeeId);

        $rules = [
            'name'                  => ['required', 'string', 'max:190'],
            'email'                 => [
                'bail',
                'required',
                'email',
                'max:190',
                $emailRule,
            ],
            'password'              => [
                $employeeId ? 'nullable' : 'required',
                'string',
                'min:6'
            ],
            'password_confirmation' => [$employeeId ? 'nullable' : 'required', 'string', 'min:6'],
            'username'              => [
                'nullable',
                'max:190',
                Rule::unique("users", "username")->ignore($employeeId)
            ],
            'device_token'          => ['nullable', 'string'],
            'web_token'             => ['nullable', 'string'],
            'phone'                 => [
                'nullable',
                'string',
                'max:20',
                !$tenant || Settings::group('company')->get('company_country_code') ? new ValidPhone() : 'regex:/\A[0-9]+\z/',
                Rule::unique("users", "phone")->ignore($employeeId)
            ],
            'branch_id'             => $tenant ? ['nullable', 'integer', 'min:0'] : ['nullable', 'numeric'],
            'status'                => ['required', 'numeric', 'max:24'],
            'country_code'          => [$tenant ? 'nullable' : 'required', 'string', 'max:20'],
        ];

        if (static::USER_PARAMETER === 'administrator') {
            unset($rules['username'], $rules['device_token'], $rules['web_token']);
        }

        return $rules;
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if ($this->password !== $this->password_confirmation) {
                $validator->errors()->add('password_confirmation', 'The password confirmation does not match.');
            }
        });
    }
}
