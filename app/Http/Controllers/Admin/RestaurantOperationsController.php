<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Currency;
use App\Tenancy\RestaurantContext;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RestaurantOperationsController extends Controller
{
    public function show(RestaurantContext $context): JsonResponse
    {
        abort_unless($context->membership?->isOwner(), 403);

        return response()->json([
            'settings' => Arr::only($context->siteSettings(), [
                'site_default_branch', 'site_default_timezone', 'site_default_currency', 'site_food_preparation_time',
            ]) + ['site_food_preparation_time' => 30],
            'branches' => Branch::where('status', Status::ACTIVE)->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'currencies' => Currency::orderBy('code')->get(['id', 'name', 'code', 'symbol']),
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request, RestaurantContext $context): JsonResponse
    {
        abort_unless($context->membership?->isOwner(), 403);
        $data = $request->validate([
            'site_default_timezone' => ['required', 'timezone'],
            'site_default_currency' => ['required', 'integer', 'exists:currencies,id'],
            'site_default_branch' => ['required', 'integer', Rule::exists('branches', 'id')
                ->where('restaurant_id', $context->id())->where('status', Status::ACTIVE)->whereNull('archived_at')],
            'site_food_preparation_time' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        DB::transaction(function () use ($context, $data) {
            $context->restaurant->update([
                'currency_id' => $data['site_default_currency'],
                'timezone' => $data['site_default_timezone'],
            ]);
            Settings::restaurantSite()->set(Arr::only($data, ['site_default_branch', 'site_food_preparation_time']));
        });

        $context->restaurant->unsetRelation('currency');
        $context->forgetSiteSettings();

        return $this->show($context);
    }
}
