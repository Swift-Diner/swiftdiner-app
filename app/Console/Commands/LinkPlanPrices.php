<?php

namespace App\Console\Commands;

use App\Billing\Catalogue\PlanCatalogue;
use App\Billing\Contracts\BillingProvider;
use App\Billing\Provider\ProviderException;
use App\Models\Billing\Plan;
use App\Models\Billing\PlanPrice;
use App\Platform\PlatformActor;
use App\Platform\PlatformAudit;
use Illuminate\Console\Command;

class LinkPlanPrices extends Command
{
    protected $signature = 'billing:link-prices {--reason=Billing setup}';

    protected $description = 'Create Paystack plans for the current prices that have none, so owners can pay for them';

    public function handle(PlanCatalogue $catalogue, BillingProvider $provider, PlatformAudit $audit, PlatformActor $actor): int
    {
        if (!$provider->isConfigured()) {
            $this->error('Set BILLING_PAYSTACK_SECRET_KEY first.');

            return self::FAILURE;
        }
        $prices = Plan::whereNull('retired_at')->orderBy('rank')->get()
            ->flatMap(fn (Plan $plan) => $plan->currentVersion()?->prices()->with('version.plan')->get() ?? [])
            ->reject(fn (PlanPrice $price) => $price->isPayable());
        if ($prices->isEmpty()) {
            $this->info('Every current price already has a Paystack plan.');

            return self::SUCCESS;
        }

        $this->table(['Plan', 'Billed', 'Price'], $prices->map(fn (PlanPrice $price) => [
            $price->version->plan->name, $price->interval->value, $price->currency.' '.number_format($price->amount / 100, 2),
        ])->all());
        $mode = str_starts_with((string) config('billing.paystack.secret_key'), 'sk_live_') ? 'LIVE' : 'test';
        if (!$this->confirm("Create these plans in Paystack ({$mode} mode)? Owners can then pay these prices.", false)) {
            return self::FAILURE;
        }

        $actor->becomeConsole();
        foreach ($prices as $price) {
            try {
                $audit->provider('plan.price_linked', $price, null, (string) $this->option('reason'), [], fn () => $catalogue->link($price),
                    fn () => ['provider_plan_code' => $price->provider_plan_code]);
            } catch (ProviderException $exception) {
                $this->error($exception->getMessage().' Run the command again to continue with the remaining prices.');

                return self::FAILURE;
            }
        }
        $this->info('Owners can now pay these prices.');

        return self::SUCCESS;
    }
}
