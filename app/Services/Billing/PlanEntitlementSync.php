<?php

namespace App\Services\Billing;

use App\Enums\Billing\SubscriptionStatus;
use App\Events\SubscriptionUpdated;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Support\Facades\Log;

/**
 * Carry a plan's features and quotas onto the subscriptions already on it.
 *
 * A subscription snapshots `quotas`/`features` when it is created, so the plan
 * row can be edited without reaching into anything sold yesterday. For the
 * price that is the point (a frozen number), but for what the plan *includes*
 * it meant an admin who switched a module on — or raised a limit — for a plan
 * saw nothing change for the customers already paying for it: only the next
 * buyer got it. Entitlements now follow the plan; the price still does not
 * (PlanChange / renewals keep reading the subscription's own price).
 *
 * Every non-cancelled subscription on the plan is updated, not only the usable
 * ones: a suspended workspace that pays again, or an upgrade still waiting for
 * its payment, must land on what the plan grants today, not on the day it was
 * bought. Cancelled rows are history and stay as they were sold.
 *
 * Add-ons stay where they are — they are quantities on top, and
 * Subscription::entitlements() adds them to whatever the plan now includes.
 * Support overrides are layered later still (SubscriptionGate), so they keep
 * winning.
 */
class PlanEntitlementSync
{
    public function __construct(private readonly SubscriptionGate $gate) {}

    /** @return int How many subscriptions were updated. */
    public function sync(Plan $plan): int
    {
        $updated = 0;

        Subscription::query()
            ->where('plan_id', $plan->id)
            ->where('status', '!=', SubscriptionStatus::Cancelled->value)
            ->with('tenant')
            ->chunkById(200, function ($subscriptions) use ($plan, &$updated) {
                foreach ($subscriptions as $subscription) {
                    $subscription->forceFill([
                        'quotas_snapshot' => $plan->quotas,
                        'features_snapshot' => $plan->features,
                    ]);

                    if (! $subscription->isDirty(['quotas_snapshot', 'features_snapshot'])) {
                        continue;
                    }

                    $subscription->save();
                    $updated++;

                    $tenant = $subscription->tenant;

                    if (! $tenant) {
                        continue;
                    }

                    // Entitlements are cached for a minute; without this the
                    // change looks like it did nothing and gets made twice.
                    $this->gate->forget($tenant);

                    // Only the row the workspace is actually on tells the
                    // dashboard to reload — a pending upgrade changing is not
                    // something its open tabs can show yet.
                    if ((int) $tenant->current_subscription_id === (int) $subscription->id) {
                        SubscriptionUpdated::dispatch($subscription);
                    }
                }
            });

        if ($updated > 0) {
            Log::info('Plan entitlements carried onto existing subscriptions', [
                'plan_id' => $plan->id,
                'subscriptions' => $updated,
            ]);
        }

        return $updated;
    }
}
