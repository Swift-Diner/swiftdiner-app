<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Catalogue\PlanCatalogue;
use App\Billing\Enums\Feature;
use App\Billing\Enums\Interval;
use App\Billing\Enums\Limit;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Models\Billing\PlanVersion;
use App\Models\Billing\Subscription;
use App\Platform\PlanMigration;
use App\Platform\PlatformAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends PlatformController
{
    public function __construct(private PlanCatalogue $catalogue, private PlatformAudit $audit) {}

    public function index(): JsonResponse
    {
        $subscribers = Subscription::whereNull('ended_at')->whereIn('id', BillingAccount::whereNotNull('current_subscription_id')->select('current_subscription_id'))
            ->selectRaw('plan_version_id, COUNT(*) as total')->groupBy('plan_version_id')->pluck('total', 'plan_version_id');

        return response()->json([
            'features' => array_map(fn (Feature $feature) => ['key' => $feature->value, 'label' => $feature->label()], Feature::cases()),
            'limits' => array_map(fn (Limit $limit) => ['key' => $limit->value, 'label' => $limit->label()], Limit::cases()),
            'plans' => Plan::with(['versions' => fn ($versions) => $versions->orderByDesc('version'), 'versions.features', 'versions.limits', 'versions.prices'])
                ->orderBy('rank')->get()->map(fn (Plan $plan) => $plan->only(['id', 'code', 'name', 'description', 'retired_at']) + [
                    'current_version_id' => $plan->currentVersion()?->id,
                    'versions' => $plan->versions->map(fn (PlanVersion $version) => $this->version($version) + ['subscribers' => $subscribers[$version->id] ?? 0]),
                ]),
        ]);
    }

    public function draft(Plan $plan): JsonResponse
    {
        $version = $this->audit->change('plan.drafted', $plan, null, null, [], fn () => $this->catalogue->draft($plan), fn (PlanVersion $version) => ['version' => $version->version]);

        return response()->json($this->version($version->load(['features', 'limits', 'prices'])), 201);
    }

    public function update(Request $request, PlanVersion $version): JsonResponse
    {
        $data = $request->validate([
            'features' => ['required', 'array:'.implode(',', array_column(Feature::cases(), 'value')), 'size:'.count(Feature::cases())],
            'features.*' => ['required', 'boolean'],
            'limits' => ['required', 'array:'.implode(',', array_column(Limit::cases(), 'value')), 'size:'.count(Limit::cases())],
            'limits.*' => ['required', 'integer', 'min:0', 'max:100000000'],
            'prices' => ['present', 'array', 'list', 'max:20'],
            'prices.*.interval' => ['required', Rule::enum(Interval::class)],
            'prices.*.currency' => ['required', 'string', 'size:3', 'alpha:ascii'],
            'prices.*.amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'prices.*.provider_plan_code' => ['nullable', 'string', 'max:100', 'regex:/\APLN_[A-Za-z0-9_]+\z/', 'distinct',
                Rule::unique('plan_prices', 'provider_plan_code')->whereNot('plan_version_id', $version->id)],
        ]);
        $before = $this->version($version);
        $version = $this->audit->change('plan.draft_updated', $version, null, null, $before,
            fn () => $this->catalogue->update($version, $data['features'], $data['limits'], $data['prices']), $this->version(...));

        return response()->json($this->version($version));
    }

    public function publish(Request $request, PlanVersion $version): JsonResponse
    {
        $version = $this->audit->provider('plan.published', $version, null, $this->reason($request), [], fn () => $this->catalogue->publish($version), $this->version(...));

        return response()->json($this->version($version));
    }

    public function retire(Request $request, Plan $plan): JsonResponse
    {
        $this->audit->change('plan.retired', $plan, null, $this->reason($request), [], fn () => $this->catalogue->retire($plan));

        return response()->json(['message' => 'Plan retired. Current subscribers keep it.']);
    }

    public function previewMigration(PlanVersion $version, PlanMigration $migration): JsonResponse
    {
        return response()->json($migration->preview($version));
    }

    public function migrate(Request $request, PlanVersion $version, PlanMigration $migration): JsonResponse
    {
        $expected = (int) $request->validate(['expected' => ['required', 'integer', 'min:1']])['expected'];

        return response()->json(['scheduled' => $migration->approve($version, $expected, $this->reason($request))]);
    }

    private function version(PlanVersion $version): array
    {
        return $version->only(['id', 'version', 'status', 'published_at']) + [
            'features' => $version->featureMap(), 'limits' => $version->limitMap(),
            'prices' => $version->prices->map(fn (PlanPrice $price) => $price->summary() + ['provider_plan_code' => $price->provider_plan_code])->values()->all(),
        ];
    }
}
