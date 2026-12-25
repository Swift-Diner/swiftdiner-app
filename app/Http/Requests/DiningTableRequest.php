<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Models\DiningTable;

class DiningTableRequest extends FormRequest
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
            'name'      => [
                'required',
                'string',
                'max:90',
                // ->where(function ($query) {
                //     return $query->where('branch_id', $this->input('branch_id'));
                // })
                Rule::unique('dining_tables', 'name')->ignore($this->route('diningTable')?->id),
            ],
            'size'      => ['required', 'numeric'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'status'    => ['required', 'numeric', 'max:24'],
        ];
    }
}
