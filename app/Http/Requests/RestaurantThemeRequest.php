<?php

namespace App\Http\Requests;

use App\Tenancy\RestaurantContext;

class RestaurantThemeRequest extends ThemeRequest
{
    public function authorize(): bool
    {
        return (bool) app(RestaurantContext::class)->membership?->isOwner();
    }

    public function rules(): array
    {
        return array_replace(parent::rules(), [
            'theme_favicon_logo' => ['prohibited'],
            'theme_footer_logo' => ['prohibited'],
        ]);
    }
}
