<?php

namespace App\Services;


use Exception;
use App\Models\SmsGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\PaginateRequest;
use App\Libraries\QueryExceptionLibrary;


class SmsGatewayService
{

    protected array $smsGatewayFilter = [
        'name',
        'slug',
        'status'
    ];

    protected array $exceptFilter = [
        'excepts'
    ];

    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'asc';

            return SmsGateway::with('gatewayOptions')->where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->smsGatewayFilter)) {
                        $query->where($key, 'like', '%' . $request . '%');
                    }

                    if (in_array($key, $this->exceptFilter)) {
                        $explodes = explode('|', $request);
                        if (is_array($explodes)) {
                            foreach ($explodes as $explode) {
                                $query->where('id', '!=', $explode);
                            }
                        }
                    }
                }
            })->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function update(string $slug, array $values): SmsGateway
    {
        return DB::transaction(function () use ($slug, $values) {
            $gateway = SmsGateway::where('slug', $slug)->lockForUpdate()->firstOrFail();
            foreach ($gateway->gatewayOptions()->whereIn('option', array_keys($values))->get() as $option) {
                $option->update(['value' => $values[$option->option]]);
                if (str_ends_with($option->option, '_status')) {
                    $gateway->update(['status' => $values[$option->option]]);
                }
            }

            return $gateway->load('gatewayOptions');
        });
    }
}
