<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\RestaurantThemeRequest;
use App\Models\ThemeSetting;
use App\Services\ThemeService;
use App\Tenancy\RestaurantContext;
use Illuminate\Http\JsonResponse;

class RestaurantThemeController extends Controller
{
    public function show(RestaurantContext $context, ThemeService $themes): JsonResponse
    {
        abort_unless($context->membership?->isOwner(), 403);

        return response()->json(['data' => ThemeSetting::restaurantBranding(
            $context->restaurant, ThemeSetting::branding($themes->list())
        )]);
    }

    public function update(RestaurantThemeRequest $request, RestaurantContext $context, ThemeService $themes): JsonResponse
    {
        $settings = $themes->update($request, $context->restaurant);

        return response()->json(['data' => ThemeSetting::restaurantBranding(
            $context->restaurant, ThemeSetting::branding($settings)
        )]);
    }
}
