<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\ApiwayNumbersException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\Credits\CreditPricing;
use App\Services\Email\Ses\CampaignEmailPricing;
use App\Services\Money\ExchangeRates;
use App\Services\Money\MarketMoney;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\VirtualNumbers\NumberPricing;
use App\Services\VirtualNumbers\VirtualNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Every price the platform charges per use, in one place.
 *
 * These used to sit beside the credentials of whatever they priced — the SES
 * markup under the AWS keys, the prospecting price under the CNPJá key, the
 * number markup under the API Way token, the AI markup under the token pool —
 * so "what does the platform sell, and at what margin?" had no single answer
 * and no single permission. The integration screens now hold credentials only;
 * this controller holds the money.
 *
 * Plans, their add-ons and trained agents are not here: they carry a fixed
 * price per market, typed into their own editors, and never go through a
 * markup. That includes extra gallery storage — sold per plan since Nov 2026
 * (Enums/Billing/Addon). The old platform-wide price per GB only renews the
 * balance rentals left from before, which can shrink but no longer grow, so it
 * is deliberately not editable here. Exchange rates
 * are not edited here either — they belong to the markets they convert into —
 * but they are read here, because every converted price on this page depends
 * on them.
 *
 * Each section saves on its own, and each save is audited with its before and
 * after: a margin change moves money on every later sale.
 */
class AdminPricingController extends Controller
{
    public function __construct(private readonly VirtualNumberService $numbers) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->summary()]);
    }

    /** The AI defaults: the platform markup and the price of a run with no cost. */
    public function updateAi(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'fallback_run_cents' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        return $this->save('pricing.ai_updated', $validated, CreditPricing::settings(...), CreditPricing::store(...));
    }

    public function updateNumbers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'app_prices' => ['sometimes', 'array'],
            'app_prices.*' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        return $this->save('pricing.numbers_updated', $validated, NumberPricing::settings(...), NumberPricing::store(...));
    }

    public function updateProspecting(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'price_cents' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        return $this->save(
            'pricing.prospecting_updated',
            $validated,
            fn () => ['price_cents' => ProspectingConfig::basePriceCents()],
            fn (array $values) => Setting::set(ProspectingConfig::KEY_PRICE_CENTS, (string) (int) $values['price_cents']),
        );
    }

    public function updateEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cost_usd_per_1000' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'attachment_cost_usd_per_gb' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
        ]);

        return $this->save('pricing.email_updated', $validated, CampaignEmailPricing::settings(...), CampaignEmailPricing::store(...));
    }

    /**
     * API Way's number catalog with our price and margin per app.
     *
     * Separate from index() because it calls API Way: the rest of the page
     * must open even when their portal is down or the token is not set.
     */
    public function numbersCatalog(): JsonResponse
    {
        try {
            $catalog = $this->numbers->catalog(fresh: true);
        } catch (ApiwayNumbersException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->getErrorCode(),
            ], $e->getErrorCode() === ApiwayNumbersException::UNCONFIGURED ? 503 : 502);
        }

        $costCents = (int) ($catalog['price_cents'] ?? 0);
        $overrides = NumberPricing::appPrices();

        return response()->json([
            'data' => [
                'currency' => $catalog['currency'] ?? 'BRL',
                'cost_cents' => $costCents,
                'apps' => array_map(function (array $app) use ($costCents, $overrides) {
                    $id = (string) ($app['id'] ?? '');

                    return [
                        'id' => $id,
                        'label' => $app['label'] ?? $id,
                        'cost_cents' => $costCents,
                        'price_cents' => NumberPricing::saleCents($id, $costCents),
                        'margin_cents' => NumberPricing::marginCents($id, $costCents),
                        'has_override' => array_key_exists($id, $overrides),
                    ];
                }, $catalog['apps'] ?? []),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  callable(): array<string, mixed>  $read
     * @param  callable(array<string, mixed>): void  $write
     */
    private function save(string $action, array $validated, callable $read, callable $write): JsonResponse
    {
        abort_if($validated === [], 422, 'Nothing to update.');

        $before = $read();
        $write($validated);
        $after = $read();

        AuditLog::record(
            $action,
            'Changed: '.implode(', ', array_keys($validated)),
            ['before' => $before, 'after' => $after],
        );

        return response()->json(['message' => 'Pricing updated', 'data' => $this->summary()]);
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $base = MarketMoney::baseCurrency();
        $ai = CreditPricing::settings();

        return [
            'base_currency' => $base,
            // Units per USD, per currency. Read-only here: Markets edits them.
            'rates' => ExchangeRates::all(),
            'ai' => [
                'markup_pct' => $ai['markup_pct'],
                'fallback_run_cents' => $ai['fallback_run_cents'],
                'usd_rate' => $ai['usd_brl_rate'],
            ],
            'numbers' => NumberPricing::settings(),
            'prospecting' => [
                'price_cents' => ProspectingConfig::basePriceCents(),
            ],
            'email' => CampaignEmailPricing::settings() + [
                'block_price_cents' => CampaignEmailPricing::blockPriceCents($base),
                'data_block_price_cents' => CampaignEmailPricing::dataBlockPriceCents($base),
                'usd_rate' => ExchangeRates::has($base) ? ExchangeRates::perUsd($base) : null,
            ],
        ];
    }
}
