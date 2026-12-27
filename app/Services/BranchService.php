<?php

namespace App\Services;


use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\Limit;
use App\Http\Requests\BranchRequest;
use App\Http\Requests\PaginateRequest;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Scopes\BranchScope;
use App\Enums\OrderStatus;
use App\Enums\Status;
use App\Tenancy\RestaurantContext;
use Exception;
use Illuminate\Support\Facades\Log;
use Dipokhalder\Settings\Facades\Settings;
use App\Libraries\QueryExceptionLibrary;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class BranchService
{
    public function __construct(private EntitlementService $entitlements, private RestaurantContext $context) {}

    protected array $branchFilter = [
        'name',
        'email',
        'phone',
        'latitude',
        'longitude',
        'city',
        'state',
        'zip_code',
        'address',
        'status'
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
            $orderType   = $request->get('order_type') ?? 'desc';

            return Branch::where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->branchFilter)) {
                        $query->where($key, 'like', '%' . $request . '%');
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

    /**
     * @throws Exception
     */
    public function store(BranchRequest $request)
    {
        try {
            return $this->entitlements->guardCapacity($this->context->id(), [Limit::Branches],
                fn () => Branch::create($request->validated()));
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(BranchRequest $request, Branch $branch)
    {
        try {
            // Reactivating a branch also brings back its active tables, so both limits apply.
            return $this->entitlements->guardCapacity($this->context->id(), [Limit::Branches, Limit::DiningTables], function () use ($request, $branch) {
                $branch->update($request->validated());
                if ($this->context->id() && $branch->status === Status::ACTIVE && $branch->archived_at) {
                    $branch->forceFill(['archived_at' => null])->save();
                }

                return $branch;
            });
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function destroy(Branch $branch): void
    {
        try {
            if (app(RestaurantContext::class)->id()) {
                $openOrders = Order::withoutGlobalScope(BranchScope::class)->where('branch_id', $branch->id)
                    ->whereNotIn('status', [OrderStatus::DELIVERED, OrderStatus::CANCELED, OrderStatus::REJECTED, OrderStatus::RETURNED])->exists();
                if ($openOrders) {
                    throw new Exception('Resolve open orders before archiving this branch.', 422);
                }
                $branch->forceFill(['status' => Status::INACTIVE, 'archived_at' => now()])->save();

                return;
            }

            if (Settings::group('site')->get("site_default_branch") != $branch->id) {
                $branch->delete();
            } else {
                throw new Exception("Default branch not deletable", 422);
            }
        } catch (Exception $exception) {
            // Log::info($exception->getMessage());
            // throw new Exception(QueryExceptionLibrary::message($exception), 422);
            Log::info(QueryExceptionLibrary::message($exception));
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Branch $branch): Branch
    {
        try {
            return $branch;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
