<?php

namespace App\Services;

use Exception;
use App\Models\DefaultAccess;
use App\Tenancy\RestaurantAccess;
use App\Tenancy\RestaurantContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Dipokhalder\Settings\Facades\Settings;
use App\Libraries\QueryExceptionLibrary;

class DefaultAccessService
{
    /**
     * @throws Exception
     */
    public function show(): array
    {
        if (app(RestaurantContext::class)->membership) {
            return ['branch_id' => app(RestaurantContext::class)->branchId];
        }

        try {
            $array         = [];
            $defaultAccess = DefaultAccess::where(['user_id' => Auth::id()])->get();
            if ($defaultAccess) {
                foreach ($defaultAccess as $default) {
                    $array[$default->name] = $default->default_id;
                }
            }
            $array['branch_id'] ??= Auth::user()?->branch_id ?: Settings::group('site')->get('site_default_branch');
            return $array;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function storeOrUpdate($request = []): array
    {
        if ($membership = app(RestaurantContext::class)->membership) {
            $branch = app(RestaurantAccess::class)->branches($membership)->findOrFail($request['branch_id'] ?? null);
            DefaultAccess::updateOrCreate(['user_id' => Auth::id(), 'name' => 'branch_id'], ['default_id' => $branch->id]);
            app(RestaurantContext::class)->branchId = $branch->id;

            return ['branch_id' => $branch->id];
        }

        try {
            if (!blank($request)) {
                foreach ($request as $key => $item) {
                    if ($key == 'branch_id') {
                        if (Auth::user()->branch_id != '0') {
                            $item = Auth::user()->branch_id;
                        }
                    }
                    $defaultAccess             = DefaultAccess::firstOrNew(['user_id' => Auth::id(), 'name' => $key]);
                    $defaultAccess->default_id = $item;
                    $defaultAccess->save();
                }
            }
            return $this->show();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
