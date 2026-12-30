<?php

namespace App\Services;

use Exception;
use App\Enums\Activity;
use App\Models\PaymentGateway;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\PaginateRequest;
use Illuminate\Support\Facades\DB;
use App\Tenancy\RestaurantContext;
use Illuminate\Support\Collection;
use App\Libraries\QueryExceptionLibrary;


class PaymentGatewayService
{
    protected array $paymentGatewayFilter = [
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
    public function list(PaginateRequest $request, bool $includeOptions = true)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'asc';

            return PaymentGateway::query()->when($includeOptions, fn ($query) => $query->with('gatewayOptions'))->where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->paymentGatewayFilter)) {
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

    public function configuration(): Collection
    {
        $gateways = PaymentGateway::with('gatewayOptions')->orderBy('id')->get()->keyBy('slug');
        foreach ($this->templates()->get() as $template) {
            if (!$gateways->has($template->slug)) {
                $template->status = Activity::DISABLE;
                foreach ($template->gatewayOptions as $option) {
                    $option->value = str_ends_with($option->option, '_status') ? Activity::DISABLE : null;
                }
                $gateways->put($template->slug, $template);
            }
        }

        return $gateways->filter(fn (PaymentGateway $gateway) => $gateway->gatewayOptions->isNotEmpty())->values();
    }

    public function update(string $slug, array $values): PaymentGateway
    {
        return DB::transaction(function () use ($slug, $values) {
            $restaurant = app(RestaurantContext::class)->restaurant;
            if ($restaurant) {
                $restaurant->newQuery()->whereKey($restaurant->id)->lockForUpdate()->firstOrFail();
            }
            $gateway = PaymentGateway::where('slug', $slug)->first();
            if (!$gateway) {
                $template = $this->templates()->where('slug', $slug)->firstOrFail();
                $gateway = PaymentGateway::create($template->only('name', 'slug', 'misc') + ['status' => Activity::DISABLE]);
                foreach ($template->gatewayOptions as $option) {
                    $gateway->gatewayOptions()->create($option->only('option', 'type', 'activities'));
                }
            }
            abort_unless($gateway, 404, 'Payment gateway is unavailable.');

            foreach ($gateway->gatewayOptions()->whereIn('option', array_keys($values))->get() as $option) {
                $option->update(['value' => $values[$option->option]]);
                if ($option->option === $slug.'_status') {
                    $gateway->update(['status' => $values[$option->option]]);
                }
            }

            return $gateway->load('gatewayOptions');
        });
    }

    private function templates()
    {
        return PaymentGateway::withoutGlobalScope('restaurant')
            ->where(fn ($query) => $query->whereNull('restaurant_id')
                ->orWhereIn('restaurant_id', \App\Models\Restaurant::where('migrated_legacy', true)->select('id')))
            ->with('gatewayOptions')->orderByRaw('CASE WHEN restaurant_id IS NULL THEN 0 ELSE 1 END')->orderBy('id');
    }
}
