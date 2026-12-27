<?php

namespace App\Console\Commands;

use App\Billing\Entitlements\CapacityCounter;
use App\Billing\Entitlements\UsageMeter;
use App\Billing\Subscriptions\BillingAccounts;
use App\Billing\Subscriptions\SubscriptionBook;
use App\Models\Billing\BillingAccount;
use App\Models\Billing\Plan;
use App\Models\Restaurant;
use App\Platform\PlatformActor;
use App\Platform\PlatformAudit;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class BackfillBilling extends Command
{
    protected $signature = 'billing:backfill
        {--plan= : Plan code that existing restaurants use during the transition}
        {--until= : Date on which that transitional access ends, for example 2027-03-31}
        {--restaurant=* : Limit the run to these restaurant IDs}
        {--apply : Save the changes}';

    protected $description = 'Preview or create billing accounts, transitional plans, and this month\'s order count for existing restaurants';

    public function handle(BillingAccounts $accounts, SubscriptionBook $book, CapacityCounter $capacity, UsageMeter $usage, PlatformAudit $audit, PlatformActor $actor): int
    {
        [$version, $until] = $this->transition();
        if ($this->option('plan') && (!$version || !$until)) {
            $this->error('Give a published --plan together with a future --until date.');

            return self::FAILURE;
        }
        $actor->becomeConsole();
        $rows = [];
        $failed = 0;

        Restaurant::when($this->option('restaurant'), fn ($query, $ids) => $query->whereKey($ids))->orderBy('id')
            ->chunkById(100, function ($restaurants) use (&$rows, &$failed, $accounts, $book, $capacity, $usage, $audit, $version, $until) {
                foreach ($restaurants as $restaurant) {
                    $account = BillingAccount::where('restaurant_id', $restaurant->id)->first();
                    $counts = $capacity->counts($restaurant->id);
                    $over = $version ? array_keys(array_filter($counts, fn ($count, $key) => $count > $version->limitMap()[$key], ARRAY_FILTER_USE_BOTH)) : [];
                    $assign = $version && !$account?->current_subscription_id;
                    $rows[] = [$restaurant->id, $restaurant->name, $account ? 'exists' : 'create', $assign ? $version->plan->name.' until '.$until->toDateString() : 'unchanged',
                        $usage->used($restaurant->id).' → '.max($usage->used($restaurant->id), $usage->ordersOnRecord($restaurant->id)), implode(', ', $over) ?: 'none'];
                    if (!$this->option('apply')) {
                        continue;
                    }
                    try {
                        DB::transaction(function () use ($restaurant, $accounts, $book, $audit, $version, $until, $assign, $account) {
                            // Existing restaurants start without enforcement, which is switched on one by one.
                            $restaurant = Restaurant::lockForUpdate()->findOrFail($restaurant->id);
                            $accounts->adopt($restaurant);
                            if ($assign) {
                                $book->write($restaurant->id, fn (BillingAccount $locked) => $locked->current_subscription_id ? null : $book->assign($locked, $version, $until));
                            }
                            if (!$account || $assign) {
                                $audit->record('billing.backfilled', 'succeeded', $restaurant, $restaurant->id, 'Billing rollout', [],
                                    $assign ? ['plan' => $version->plan->code, 'version' => $version->version, 'ends_at' => $until->toIso8601String()] : []);
                            }
                        });
                    } catch (Throwable $exception) {
                        report($exception);
                        $failed++;
                        $this->error("Restaurant {$restaurant->id} was not changed: ".class_basename($exception));
                    }
                }
            });

        $this->table(['ID', 'Restaurant', 'Account', 'Plan', 'Orders this month', 'Over the plan limit'], $rows);
        $this->info($this->option('apply') ? 'Backfill finished. Enforcement is unchanged.' : 'Preview only. Run again with --apply to save.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function transition(): array
    {
        $version = $this->option('plan') ? Plan::where('code', $this->option('plan'))->first()?->currentVersion()?->load('plan', 'limits', 'features') : null;
        $until = rescue(fn () => $this->option('until') ? CarbonImmutable::parse($this->option('until'))->endOfDay() : null, null, false);

        return [$version, $until?->isFuture() ? $until : null];
    }
}
