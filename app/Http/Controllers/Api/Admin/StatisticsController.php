<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Billing\InvoiceStatus;
use App\Enums\Billing\PaymentMethod;
use App\Enums\Connection\Channel;
use App\Enums\Connection\Status;
use App\Http\Controllers\Controller;
use App\Support\CountedCustomers;
use App\Support\GrowthStats;

class StatisticsController extends Controller
{
    /**
     * Platform analytics: totals, 12-month cumulative growth per entity,
     * and channel/status breakdowns. Courtesy workspaces are not in any of
     * them; `totals.courtesy` says how many were left out.
     */
    public function index()
    {
        $channels = CountedCustomers::connections()->selectRaw('channel, COUNT(*) as c')
            ->groupBy('channel')->get()
            ->map(fn ($r) => [
                'channel' => $r->channel instanceof Channel ? $r->channel->value : $r->channel,
                'count' => (int) $r->c,
            ])->values();

        $statuses = CountedCustomers::connections()->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')->get()
            ->map(fn ($r) => [
                'status' => $r->status instanceof Status ? $r->status->value : $r->status,
                'count' => (int) $r->c,
            ])->values();

        return response()->json([
            'data' => [
                'totals' => [
                    'customers' => CountedCustomers::tenants()->count(),
                    'courtesy' => count(CountedCustomers::excludedIds()),
                    'users' => CountedCustomers::users()->count(),
                    'connections' => CountedCustomers::connections()->count(),
                    'conversations' => CountedCustomers::conversations()->count(),
                    'contacts' => CountedCustomers::contacts()->count(),
                ],
                'growth' => [
                    'customers' => GrowthStats::cumulative(fn () => CountedCustomers::tenants()),
                    'users' => GrowthStats::cumulative(fn () => CountedCustomers::users()),
                    'connections' => GrowthStats::cumulative(fn () => CountedCustomers::connections()),
                    'conversations' => GrowthStats::cumulative(fn () => CountedCustomers::conversations()),
                ],
                'channels' => $channels,
                'statuses' => $statuses,
            ],
        ]);
    }

    /**
     * Money actually received, bucketed by when it landed (`paid_at`).
     *
     * Net by construction: a refund flips the invoice `paid → refunded` in place,
     * so it drops out of these sums on its own — the `refunds` block below is for
     * visibility, not a second subtraction. Comped subscriptions raise no invoice
     * and so contribute nothing, which is correct. Courtesy workspaces are left
     * out even when they did pay for something — see CountedCustomers.
     *
     * Caveat: with no `refunded_at` column, a refund reduces the month the invoice
     * was *paid*, so a past month's figure can change retroactively.
     */
    public function revenue()
    {
        // ⚠️ Scoped to one currency, and that is the substantive change here: a
        // sum across currencies is not a number. Adding R$ 10 to Rp 10.000
        // produces 10.010 of nothing, and the page used to do exactly that
        // while labelling the result with the currency of an arbitrary row.
        // The headline stays the platform's home currency; every other one is
        // listed beside it, each summed on its own.
        $base = \App\Services\Money\MarketMoney::baseCurrency();

        // Qualified: by_plan joins subscriptions, which has its own `status`.
        $paid = fn () => CountedCustomers::invoices()
            ->where('invoices.status', InvoiceStatus::Paid->value)
            ->where('invoices.currency', $base);

        $months = GrowthStats::months();
        $expr = GrowthStats::monthExpr('paid_at');

        $byMonth = $paid()
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', $months->first())
            ->selectRaw("$expr as period, SUM(amount_cents) as total")
            ->groupBy('period')
            ->pluck('total', 'period');

        // Seed every month so gaps render as zero rather than vanishing.
        $series = $months->map(fn ($m) => [
            'period' => $m->format('Y-m'),
            'total' => (int) ($byMonth[$m->format('Y-m')] ?? 0),
        ])->values()->all();

        $sumBetween = fn ($from, $to) => (int) $paid()
            ->whereBetween('paid_at', [$from, $to])
            ->sum('amount_cents');

        $thisMonth = $sumBetween(now()->startOfMonth(), now()->endOfMonth());
        $lastMonth = $sumBetween(now()->subMonth()->startOfMonth(), now()->subMonth()->endOfMonth());

        $byPlan = $paid()
            ->join('subscriptions', 'invoices.subscription_id', '=', 'subscriptions.id')
            ->leftJoin('plans', 'subscriptions.plan_id', '=', 'plans.id')
            ->selectRaw('plans.name as name, SUM(invoices.amount_cents) as total')
            ->groupBy('plans.name')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['name' => $r->name ?? '—', 'total' => (int) $r->total])
            ->values();

        $byMethod = $paid()
            ->selectRaw('payment_method, SUM(amount_cents) as total')
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($r) => [
                'method' => $r->payment_method instanceof PaymentMethod
                    ? $r->payment_method->value
                    : $r->payment_method,
                'total' => (int) $r->total,
            ])->values();

        $refunded = CountedCustomers::invoices()
            ->where('status', InvoiceStatus::Refunded->value)
            ->where('currency', $base);

        return response()->json([
            'data' => [
                'currency' => $base,
                // Money that arrived in another country's currency, each
                // summed on its own. Empty until a second market is paid in —
                // and never folded into the totals above.
                'by_currency' => CountedCustomers::invoices()
                    ->where('invoices.status', InvoiceStatus::Paid->value)
                    ->where('invoices.currency', '!=', $base)
                    ->selectRaw('currency, SUM(amount_cents) as total, COUNT(*) as invoices')
                    ->groupBy('currency')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($row) => [
                        'currency' => $row->currency,
                        'total' => (int) $row->total,
                        'invoices' => (int) $row->invoices,
                    ])->values(),
                'totals' => [
                    'this_month' => $thisMonth,
                    'last_month' => $lastMonth,
                    'delta_pct' => $lastMonth === 0
                        ? ($thisMonth > 0 ? 100.0 : 0.0)
                        : round((($thisMonth - $lastMonth) / $lastMonth) * 100, 1),
                    'all_time' => (int) $paid()->sum('amount_cents'),
                ],
                'series' => $series,
                'by_plan' => $byPlan,
                'by_method' => $byMethod,
                'refunds' => [
                    'count' => (clone $refunded)->count(),
                    'total' => (int) (clone $refunded)->sum('amount_cents'),
                ],
            ],
        ]);
    }
}
