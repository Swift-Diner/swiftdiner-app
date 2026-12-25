<?php

namespace App\Rules;

use App\Models\Item;
use Illuminate\Contracts\Validation\Rule;

class ValidJsonOrder implements Rule
{
    public $message = '';
    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value): bool
    {

        $requestItems = is_string($value) ? json_decode($value) : null;
        if (!is_array($requestItems) || $requestItems === []) {
            $this->message = 'This :attribute must be json.';
            return false;
        }

        $ids = [];
        foreach ($requestItems as $item) {
            $id = is_object($item) ? filter_var($item->item_id ?? null, FILTER_VALIDATE_INT) : false;
            if (!$id || $id < 1) {
                $this->message = 'Each order line must select an item.';

                return false;
            }
            $ids[$id] = $id;
        }
        if (Item::whereIn('id', array_values($ids))->count() !== count($ids)) {
            $this->message = 'An order item is unavailable in this restaurant.';

            return false;
        }

        return true;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message(): string
    {
        return $this->message;
    }
}
