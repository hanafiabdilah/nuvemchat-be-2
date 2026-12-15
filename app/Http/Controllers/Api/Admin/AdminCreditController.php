<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Credit\CreditTransactionType;
use App\Http\Controllers\Controller;
use App\Models\AiModelPrice;
use App\Models\AuditLog;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\Market;
use App\Models\Tenant;
use App\Services\Market\MarketResolver;
use App\Services\Money\ExchangeRates;
use App\Services\Money\MarketMoney;
use App\Services\Credits\CreditPricing;
use App\Services\Credits\CreditService;
use App\Support\CountedCustomers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Back Office: prepaid AI balances, and the one lever support needs over them.
 *
 * The lever is the point of the page. Without a way to comp credit after an
 * outage — or to take back a debit that should never have been written — the
 * only remedy available to support is refunding a Pix, which returns the money
 * but not the service, and leaves the ledger claiming the workspace spent
 * something it did not.
 */
class AdminCreditController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly CreditService $credits,
    ) {}

    /**
     * Wallets of one market, biggest balance first, with the period's movement
     * beside each.
     *
     * A balance alone does not distinguish a workspace that deposited R$200
     * and has not started from one that deposits R$200 every week — and only
     * the second is a customer.
     *
     * ⚠️ Always exactly one market, never "all": a page that lists reais and
     * rupiah side by side has no total, and its tiles would either add the two
     * or quietly pick one. The default is the home market. For any other, each
     * amount comes with `to_base_rate` so the page can print an estimate in the
     * platform's own money beside it — null when no rate is set, because an
     * estimate from an invented rate is worse than none.
     */
    public function index(Request $request): JsonResponse
    {
        $markets = Market::query()->orderBy('code')->get(['code', 'name', 'currency']);

        $code = strtoupper((string) $request->query('market', MarketResolver::defaultCode()));
        $market = $markets->firstWhere('code', $code)
            ?? $markets->firstWhere('code', MarketResolver::defaultCode())
            ?? $markets->first();

        $baseCurrency = MarketMoney::baseCurrency();
        $currency = $market?->currency ?: $baseCurrency;

        $wallets = CreditWallet::query()
            ->with('tenant.user:id,name,email')
            ->when($market, fn ($query) => $query->whereHas(
                'tenant',
                fn ($tenant) => $tenant->where('market_code', $market->code),
            ))
            ->orderByDesc('balance_cents')
            ->paginate(self::PER_PAGE);

        $movement = CreditTransaction::query()
            ->whereIn('tenant_id', collect($wallets->items())->pluck('tenant_id'))
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('tenant_id,
                SUM(CASE WHEN amount_cents > 0 THEN amount_cents ELSE 0 END) as topped_up,
                SUM(CASE WHEN amount_cents < 0 THEN -amount_cents ELSE 0 END) as spent,
                SUM(CASE WHEN type = ? THEN 1 ELSE 0 END) as runs', [CreditTransactionType::Usage->value])
            ->groupBy('tenant_id')
            ->get()
            ->keyBy('tenant_id');

        return response()->json([
            'data' => collect($wallets->items())->map(fn (CreditWallet $wallet) => [
                'tenant_id' => $wallet->tenant_id,
                'name' => $wallet->tenant?->user?->name ?? "Tenant #{$wallet->tenant_id}",
                'email' => $wallet->tenant?->user?->email,
                'balance_cents' => $wallet->balance_cents,
                'currency' => $wallet->currency,
                'topped_up_cents_30d' => (int) ($movement[$wallet->tenant_id]->topped_up ?? 0),
                'spent_cents_30d' => (int) ($movement[$wallet->tenant_id]->spent ?? 0),
                'runs_30d' => (int) ($movement[$wallet->tenant_id]->runs ?? 0),
            ])->values(),
            'meta' => [
                'current_page' => $wallets->currentPage(),
                'last_page' => $wallets->lastPage(),
                'total' => $wallets->total(),
            ],
            'pricing' => CreditPricing::settings(),
            // The floor and the warning as this market sees them, in its own
            // money — the numbers the Balance settings dialog edits.
            'balance_settings' => CreditPricing::balanceSettingsFor($currency),
            'market' => [
                'code' => $market?->code,
                'name' => $market?->name,
                'currency' => $currency,
            ],
            'markets' => $markets->map(fn (Market $m) => [
                'code' => $m->code,
                'name' => $m->name,
                'currency' => $m->currency,
            ])->values(),
            'base_currency' => $baseCurrency,
            'to_base_rate' => $this->toBaseRate($currency, $baseCurrency),
        ]);
    }

    /**
     * Balance held for customers across the platform, one line per currency.
     *
     * Held money is a liability — service paid for and not yet delivered —
     * and reais plus rupiah is not an amount, so it is never added across
     * currencies. Only positive balances count: a wallet below zero owes the
     * platform, it does not hold anything. Courtesy workspaces are not counted.
     */
    public function summary(): JsonResponse
    {
        $held = CreditWallet::query()
            ->where('balance_cents', '>', 0)
            ->whereNotIn('tenant_id', CountedCustomers::excludedIds())
            ->selectRaw('currency, SUM(balance_cents) as held, COUNT(*) as wallets')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        return response()->json([
            'data' => [
                'base_currency' => MarketMoney::baseCurrency(),
                'held' => $held->map(fn ($row) => [
                    'currency' => $row->currency,
                    'cents' => (int) $row->held,
                    'wallets' => (int) $row->wallets,
                ])->values(),
            ],
        ]);
    }

    /**
     * Base units per one unit of `$currency`, through USD like every other
     * conversion. Null when either side has no rate.
     */
    private function toBaseRate(string $currency, string $base): ?float
    {
        if (strtoupper($currency) === strtoupper($base)) {
            return 1.0;
        }

        $from = ExchangeRates::perUsd($currency);
        $to = ExchangeRates::perUsd($base);

        return $from > 0 && $to > 0 ? $to / $from : null;
    }

    /**
     * Change the commercial numbers of the rental offering.
     *
     * These are prices, and prices are set by whoever runs the business — a
     * markup that needs a deploy is a markup nobody adjusts. Stored in the
     * `settings` table, the same DB-only pattern as the payment service and ProxyBR
     * credentials.
     *
     * ⚠️ Changing them is not retroactive, and that is the point: every debit
     * copies the rate and markup it used onto its own ledger row, so a charge
     * from March still explains itself in July.
     *
     * `markup_pct` may be zero — running the offering at cost is a legitimate
     * decision (a promotion, a migration) — but the rate may not: a zero rate
     * would price every run at the fallback and read as if the hub had stopped
     * reporting cost, which is a misconfiguration disguised as a different
     * problem.
     */
    public function updatePricing(Request $request): JsonResponse
    {
        // Each field is optional on its own, because the two halves of this
        // block are set on different screens: the margin, the FX rate and the
        // fallback price belong with the offering (AI Tokens, beside the model
        // list they price), while the top-up floor and the low-balance warning
        // belong with the balances. A screen must be able to save its half
        // without resending the other's.
        $validated = $request->validate([
            'markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'usd_brl_rate' => ['sometimes', 'numeric', 'min:0.01', 'max:1000'],
            'fallback_run_cents' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'min_topup_cents' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'low_balance_cents' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
        ]);

        abort_if($validated === [], 422, 'Nothing to update.');

        $before = CreditPricing::settings();

        CreditPricing::store($validated);

        AuditLog::record(
            'credit.pricing_updated',
            'Changed: '.implode(', ', array_keys($validated)),
            ['before' => $before, 'after' => CreditPricing::settings()],
            $request->user(),
        );

        return response()->json([
            'message' => 'Pricing updated',
            'pricing' => CreditPricing::settings(),
        ]);
    }

    /**
     * Set one market's top-up floor and low-balance warning, in its currency.
     *
     * In the home market this edits the platform numbers every other market is
     * converted from. Elsewhere it stores that currency's own amounts; sending
     * null for a field returns it to the converted home number.
     */
    public function updateBalanceSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'market' => ['required', 'string', 'exists:markets,code'],
            'min_topup_cents' => ['present', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'low_balance_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000000'],
        ]);

        $market = Market::query()->findOrFail(strtoupper($validated['market']));
        $currency = $market->currency ?: MarketMoney::baseCurrency();
        $values = array_intersect_key($validated, array_flip(['min_topup_cents', 'low_balance_cents']));

        // The home market has nothing to fall back to: its numbers are the
        // fallback. A blank there is a mistake, not a reset.
        if (strtoupper($currency) === strtoupper(MarketMoney::baseCurrency())) {
            $request->validate([
                'min_topup_cents' => ['required'],
                'low_balance_cents' => ['required'],
            ]);
        }

        $before = CreditPricing::balanceSettingsFor($currency);

        CreditPricing::storeBalanceSettingsFor($currency, $values);

        $after = CreditPricing::balanceSettingsFor($currency);

        AuditLog::record(
            'credit.balance_settings_updated',
            "Balance settings for {$market->code} ({$currency})",
            ['market' => $market->code, 'before' => $before, 'after' => $after],
            $request->user(),
        );

        return response()->json([
            'message' => 'Balance settings updated',
            'balance_settings' => $after,
            'pricing' => CreditPricing::settings(),
        ]);
    }

    /**
     * Per-model prices and margins.
     *
     * Returned raw (USD list price, markup or null) rather than as the computed
     * BRL figures the customer sees: this is the editor, and an editor that
     * shows the output instead of the input cannot be edited.
     */
    public function models(): JsonResponse
    {
        return response()->json([
            'data' => AiModelPrice::query()
                ->orderBy('sort_order')
                ->orderBy('provider')
                ->orderBy('model')
                ->get()
                ->map(fn (AiModelPrice $price) => [
                    'id' => $price->id,
                    'provider' => $price->provider,
                    'model' => $price->model,
                    'label' => $price->label,
                    'input_usd_per_1m' => $price->input_usd_per_1m === null ? null : (float) $price->input_usd_per_1m,
                    'output_usd_per_1m' => $price->output_usd_per_1m === null ? null : (float) $price->output_usd_per_1m,
                    'markup_pct' => $price->markup_pct === null ? null : (float) $price->markup_pct,
                    'is_listed' => $price->is_listed,
                    'sort_order' => $price->sort_order,
                ])->values(),
            // The list exactly as a customer sees it, so the effect of a margin
            // change is visible in the screen that made it rather than only in
            // the customer's.
            'preview' => CreditPricing::priceList(),
            'defaults' => CreditPricing::settings(),
        ]);
    }

    /**
     * Create or update one model's price row.
     *
     * Upsert on (provider, model) rather than a plain create: that pair is the
     * identity, and a second row for the same model would make "which markup
     * applies?" unanswerable.
     */
    public function upsertModel(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'max:50'],
            'model' => ['required', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:120'],
            'input_usd_per_1m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'output_usd_per_1m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // Null is meaningful: "use the platform markup", not "no margin".
            'markup_pct' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'is_listed' => ['boolean'],
        ]);

        $provider = strtoupper($validated['provider']);

        // Position is not something the form asks for any more — it is set by
        // dragging rows, not by computing integers — so a save must never touch
        // it. An absent value used to mean zero, which sent every edited row to
        // the top of the customer's price list.
        $sortOrder = AiModelPrice::query()
            ->whereRaw('UPPER(provider) = ?', [$provider])
            ->whereRaw('LOWER(model) = ?', [strtolower($validated['model'])])
            ->value('sort_order')
            ?? ((int) AiModelPrice::max('sort_order') + 1);

        $price = AiModelPrice::updateOrCreate(
            [
                'provider' => $provider,
                'model' => $validated['model'],
            ],
            [
                'label' => $validated['label'] ?? null,
                'input_usd_per_1m' => $validated['input_usd_per_1m'] ?? null,
                'output_usd_per_1m' => $validated['output_usd_per_1m'] ?? null,
                'markup_pct' => $validated['markup_pct'] ?? null,
                'is_listed' => $validated['is_listed'] ?? true,
                'sort_order' => $sortOrder,
            ],
        );

        AuditLog::record(
            'credit.model_priced',
            "{$price->provider} {$price->model}: markup ".($price->markup_pct ?? 'default'),
            $price->only(['provider', 'model', 'markup_pct', 'input_usd_per_1m', 'output_usd_per_1m', 'is_listed']),
            $request->user(),
        );

        return response()->json(['message' => 'Model price saved', 'id' => $price->id]);
    }

    /**
     * Persist a new order for the price list.
     *
     * Takes the ids in the order they should appear, because that is what a
     * drag produces — asking the caller to compute per-row integers would just
     * move the arithmetic somewhere else.
     */
    public function reorderModels(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer'],
        ]);

        foreach ($validated['ids'] as $position => $id) {
            AiModelPrice::whereKey($id)->update(['sort_order' => $position]);
        }

        return response()->json(['message' => 'Order saved']);
    }

    /**
     * Remove a model's row. The model keeps working — it simply falls back to
     * the platform markup and stops appearing on the price list.
     */
    public function destroyModel(Request $request, AiModelPrice $model): JsonResponse
    {
        AuditLog::record(
            'credit.model_price_removed',
            "{$model->provider} {$model->model}",
            $model->only(['provider', 'model']),
            $request->user(),
        );

        $model->delete();

        return response()->json(['message' => 'Model price removed']);
    }

    /**
     * One workspace's statement.
     *
     * Unlike the tenant's own view, this one carries the wholesale cost and the
     * rate each debit used: reconciling what was charged against the provider's
     * invoice is the reason the columns exist.
     */
    public function show(Tenant $tenant): JsonResponse
    {
        $wallet = $this->credits->wallet($tenant);

        $transactions = CreditTransaction::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (CreditTransaction $t) => [
                'id' => $t->id,
                'type' => $t->type->value,
                'amount_cents' => $t->amount_cents,
                'balance_after_cents' => $t->balance_after_cents,
                'description' => $t->description,
                'cost_usd' => $t->cost_usd,
                'usd_rate' => $t->usd_rate,
                'markup_pct' => $t->markup_pct,
                'estimated' => (bool) ($t->meta['estimated'] ?? false),
                'ai_hub_run_id' => $t->ai_hub_run_id,
                'invoice_id' => $t->invoice_id,
                'created_at' => $t->created_at,
            ]);

        return response()->json([
            'data' => [
                'tenant_id' => $tenant->id,
                'balance_cents' => $wallet->balance_cents,
                'currency' => $wallet->currency,
            ],
            'transactions' => $transactions,
        ]);
    }

    /**
     * Move a balance by hand, in either direction.
     *
     * A reason is required, not optional: an adjustment is the only row in the
     * ledger with no automatic explanation behind it, and one without a
     * sentence is a row nobody can defend three months later.
     */
    public function adjust(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'amount_cents' => ['required', 'integer', 'not_in:0', 'min:-10000000', 'max:10000000'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $transaction = $this->credits->adjust(
            $tenant,
            (int) $validated['amount_cents'],
            $validated['reason'],
            ['admin_id' => $request->user()->id],
        );

        AuditLog::record(
            'credit.adjusted',
            "Tenant #{$tenant->id}: ".$validated['amount_cents'].' cents — '.$validated['reason'],
            [
                'tenant_id' => $tenant->id,
                'amount_cents' => (int) $validated['amount_cents'],
                'balance_after_cents' => $transaction?->balance_after_cents,
            ],
            $request->user(),
        );

        return response()->json([
            'message' => 'Balance adjusted',
            'balance_cents' => $transaction?->balance_after_cents ?? $this->credits->balanceCents($tenant),
        ]);
    }
}
