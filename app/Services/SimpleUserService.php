<?php

namespace App\Services;

use Exception;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\PaginateRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Tenancy\RestaurantContext;


class SimpleUserService
{
    public $userFilter = ['name', 'email', 'balance', 'phone', 'status'];
    public $roleFilter = ['role_id'];


    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            $scoped = app(RestaurantContext::class)->id() !== null;

            return User::when($scoped, fn ($query) => $query->whereHas('selectedRestaurantMembership'))
                ->where(function ($query) use ($requests, $scoped) {
                    foreach ($requests as $key => $request) {
                        if (in_array($key, $this->roleFilter)) {
                            if ($scoped) {
                                $query->role((int) $request);
                            } else {
                                $query->whereHas('roles', fn ($roles) => $roles->where('id', $request));
                            }
                        }
                        if (in_array($key, $this->userFilter)) {
                            $query->where($key, 'like', '%'.$request.'%');
                        }
                    }
                })->orderBy($orderColumn, $orderType)->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
