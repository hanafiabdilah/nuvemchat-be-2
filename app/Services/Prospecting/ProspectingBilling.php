<?php

namespace App\Services\Prospecting;

use App\Enums\Credit\CreditTransactionType;
use App\Enums\Prospecting\ProspectStatus;
use App\Exceptions\Billing\InsufficientCreditException;
use App\Models\Prospect;
use App\Models\ProspectSearch;
use App\Models\Tenant;
use App\Services\Credits\CreditService;
use App\Services\Money\MarketMoney;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Prospecting is paid from the prepaid balance, per business delivered.
 *
 * How many businesses a search will find is unknown until it runs, so the
 * search's own cap is charged up front (price × the number the workspace
 * asked for) and the part it did not deliver is given back when it finishes.
 * Up front rather than afterwards for the same reason as every other priced
 * purchase here: the balance is checked under the debit's lock, so two
 * searches started at once cannot both spend money only one of them had.
 *
 * Not charged: businesses the workspace already has (a customer, company or
 * contact matched them) — selling someone their own customer is not a lead.
 * Discarding one later does not refund it; it was delivered.
 *
 * One debit and at most one reversal per search, both named after it
 * (`prospecting:search:{id}` / `reversal:…`), so settling twice — a retried
 * job, a crawl and a crash racing — can never pay back twice.
 */
class ProspectingBilling
{
    public function __construct(private readonly CreditService $credits) {}

    /** One business, in the workspace's own currency. 0 = free. */
    public function priceFor(Tenant $tenant): int
    {
        $base = ProspectingConfig::basePriceCents();

        return $base > 0 ? MarketMoney::orBase($base, $tenant) : 0;
    }

    /** @return array{price_cents: int, currency: string, balance_cents: int} */
    public function quote(Tenant $tenant): array
    {
        return [
            'price_cents' => $this->priceFor($tenant),
            'currency' => $this->credits->currencyFor($tenant),
            'balance_cents' => $this->credits->balanceCents($tenant),
        ];
    }

    /**
     * Reject before anything is created: a price that cannot be quoted in this
     * currency, or a cap the balance does not cover.
     *
     * @throws InsufficientCreditException
     * @throws ValidationException
     */
    public function assertCanStart(Tenant $tenant, int $maxResults): void
    {
        if ($this->priceFor($tenant) === 0) {
            return;
        }

        if (! MarketMoney::quotableFor($tenant)) {
            throw ValidationException::withMessages(['max_results' => __('prospecting.not_priced')]);
        }

        $total = $this->priceFor($tenant) * $maxResults;

        if (! $this->credits->canAfford($tenant, $total)) {
            throw new InsufficientCreditException($this->credits->balanceCents($tenant), $total, $this->credits->currencyFor($tenant));
        }
    }

    /** @throws InsufficientCreditException lost the race with another purchase */
    public function charge(ProspectSearch $search, Tenant $tenant): void
    {
        $price = $this->priceFor($tenant);
        $currency = $this->credits->currencyFor($tenant);

        $search->forceFill(['price_cents' => $price, 'currency' => $currency]);

        if ($price === 0) {
            $search->save();

            return;
        }

        $total = $price * $search->max_results;

        $this->credits->debit(
            $tenant,
            $total,
            CreditTransactionType::Purchase,
            self::reference($search),
            "Prospecção — {$search->query} ({$search->municipality_name}/{$search->uf}), até {$search->max_results} empresas",
            ['prospect_search_id' => $search->id, 'max_results' => $search->max_results, 'price_cents' => $price],
        );

        $search->charged_cents = $total;
        $search->save();
    }

    /**
     * Keep what was delivered, give back the rest. Never throws: it runs when
     * a search ends, and a ledger hiccup must not leave the search running.
     */
    public function settle(ProspectSearch $search): void
    {
        $billed = Prospect::query()
            ->where('prospect_search_id', $search->id)
            ->where('status', '!=', ProspectStatus::Known->value)
            ->count();

        $this->giveBack($search, min($billed, $search->max_results));
    }

    /** The search delivered nothing it should be paid for. */
    public function refundAll(ProspectSearch $search): void
    {
        $this->giveBack($search, 0);
    }

    public static function reference(ProspectSearch $search): string
    {
        return "prospecting:search:{$search->id}";
    }

    private function giveBack(ProspectSearch $search, int $billed): void
    {
        $search->billed_count = $billed;
        $refund = max(0, (int) $search->charged_cents - $billed * (int) $search->price_cents);

        if ($refund > 0 && $search->refunded_cents === 0) {
            try {
                $tenant = Tenant::find($search->tenant_id);

                if ($tenant) {
                    $this->credits->reverse(
                        $tenant,
                        $refund,
                        self::reference($search),
                        "Prospecção — devolução: {$billed} de {$search->max_results} empresas entregues",
                        ['prospect_search_id' => $search->id, 'billed' => $billed],
                    );
                    $search->refunded_cents = $refund;
                }
            } catch (Throwable $e) {
                Log::error('Prospecting: the unused part of a search could not be given back', [
                    'search_id' => $search->id,
                    'refund' => Money::format($refund, $search->currency),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $search->save();
    }
}
