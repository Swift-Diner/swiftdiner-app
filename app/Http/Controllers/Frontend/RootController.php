<?php

namespace App\Http\Controllers\Frontend;


use App\Enums\Status;
use App\Models\Analytic;
use App\Models\ThemeSetting;
use App\Http\Controllers\Auth\GoogleSignInController;
use App\Http\Controllers\Controller;
use App\Tenancy\RestaurantContext;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\Request;

class RootController extends Controller
{

    public function index(Request $request): \Illuminate\Contracts\View\Factory | \Illuminate\Contracts\View\View | \Illuminate\Contracts\Foundation\Application
    {
        $context = app(RestaurantContext::class);
        $analytics = $context->id()
            ? collect()
            : Analytic::with('analyticSections')->where(['status' => Status::ACTIVE])->get();
        $branding = ThemeSetting::branding(Settings::group('theme')->all());
        $publicBranding = $context->tableId ? ThemeSetting::restaurantBranding($context->restaurant, $branding) : null;
        $diningTableSlug = $publicBranding ? $request->segment(2) : null;
        $brandChannels = implode(' ', sscanf(($publicBranding ?? $branding)['theme_primary_color'], '#%2x%2x%2x'));
        $siteTitle = Settings::group('company')->get('company_name', config('app.name'));
        $platformTitle = config('billing.platform.name').' | Platform Admin';
        $googleSignIn = GoogleSignInController::isAvailable();
        $title = $request->is('platform', 'platform/*') ? $platformTitle : $siteTitle;

        return view('master', compact('analytics', 'branding', 'publicBranding', 'diningTableSlug', 'brandChannels', 'siteTitle', 'platformTitle', 'title', 'googleSignIn'));
    }
}
