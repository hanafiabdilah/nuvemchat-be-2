<?php

namespace App\Services\Email\Ses;

use App\Models\Setting;
use App\Models\Tenant;
use App\Services\Money\ExchangeRates;
use App\Support\Money;

/**
 * What a campaign e-mail costs the platform and what it is sold for.
 *
 * Amazon SES charges per e-mail, in dollars, and a single e-mail is worth a
 * fraction of a centavo — far below anything the ledger can debit. So e-mails
 * are sold in blocks: the first paid e-mail of a block debits the whole block,
 * the rest of it is spent from `tenants.email_prepaid_remaining`, and what is
 * left over carries to the next month (it was paid for).
 *
 * Attachments are a second meter. AWS bills them by volume (per GB), on top of
 * the per-e-mail price, and the plan's allowance does not cover them. They are
 * sold the same way: one gigabyte debited at a time, the rest of it kept in
 * `tenants.email_attachment_bytes_remaining`.
 *
 * Both prices are the AWS cost plus the same markup, converted into the
 * workspace's own currency with the rate table every other centrally-priced
 * product uses, and rounded up to the market's step. Costs and markup are Back
 * Office settings: AWS changes its price list, and the margin is a business
 * decision.
 */
class CampaignEmailPricing
{
    public const KEY_COST_USD_PER_1000 = 'ses.cost_usd_per_1000';

    public const KEY_MARKUP_PCT = 'ses.markup_pct';

    public const KEY_ATTACHMENT_COST_USD_PER_GB = 'ses.attachment_cost_usd_per_gb';

    /** E-mails one debit buys. Fixed: it is the unit the customer is quoted in. */
    public const BLOCK_SIZE = 1000;

    /**
     * What Amazon SES charges per 1,000 outbound e-mails.
     *
     * ⚠️ Not the à-la-carte US$0.10 most guides still quote. Since 21 Jul 2026
     * an account (or account × region) with no SES usage since 1 Jun 2025
     * starts on the Essentials plan: US$0.16 / 1,000 up to 10M a month
     * (aws.amazon.com/ses/pricing, read Dec 2026). The platform's account is
     * new, so that is its price. Attachments are billed on top, per GB — see
     * DEFAULT_ATTACHMENT_COST_USD_PER_GB. Editable in the Back Office, because AWS
     * changes it.
     */
    public const DEFAULT_COST_USD_PER_1000 = 0.16;

    public const DEFAULT_MARKUP_PCT = 100.0;

    /**
     * Attachment data one debit buys. 2^30 bytes, the gigabyte AWS bills in —
     * if anything it rounds in the customer's favour.
     */
    public const DATA_BLOCK_BYTES = 1073741824;

    /** What AWS charges per GB of attachments (aws.amazon.com/ses/pricing, Dec 2026). */
    public const DEFAULT_ATTACHMENT_COST_USD_PER_GB = 0.12;

    public static function costUsdPer1000(): float
    {
        $value = Setting::get(self::KEY_COST_USD_PER_1000);

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : self::DEFAULT_COST_USD_PER_1000;
    }

    public static function attachmentCostUsdPerGb(): float
    {
        $value = Setting::get(self::KEY_ATTACHMENT_COST_USD_PER_GB);

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : self::DEFAULT_ATTACHMENT_COST_USD_PER_GB;
    }

    public static function markupPct(): float
    {
        $value = Setting::get(self::KEY_MARKUP_PCT);

        return is_numeric($value) ? max(0.0, (float) $value) : self::DEFAULT_MARKUP_PCT;
    }

    /**
     * One block, in minor units of `$currency`. Null when that currency has no
     * exchange rate — "not sold here", never a number made up from the base.
     */
    public static function blockPriceCents(string $currency, int $stepCents = 1): ?int
    {
        return self::sellingPrice(self::costUsdPer1000() * (self::BLOCK_SIZE / 1000), $currency, $stepCents);
    }

    /** One gigabyte of attachments, in minor units of `$currency`. Null as above. */
    public static function dataBlockPriceCents(string $currency, int $stepCents = 1): ?int
    {
        return self::sellingPrice(self::attachmentCostUsdPerGb(), $currency, $stepCents);
    }

    public static function dataBlockPriceFor(Tenant $tenant): ?int
    {
        return self::dataBlockPriceCents($tenant->currency(), $tenant->market?->roundingCents() ?? 1);
    }

    /** An AWS cost in dollars, with the markup, in minor units of `$currency`. */
    private static function sellingPrice(float $costUsd, string $currency, int $stepCents): ?int
    {
        if (! ExchangeRates::has($currency)) {
            return null;
        }

        $usd = $costUsd * (1 + self::markupPct() / 100);

        // Six places before the ceiling, like every other conversion here:
        // binary floating point would otherwise charge a whole extra unit.
        $minor = (int) ceil(round($usd * 100 * ExchangeRates::perUsd($currency), 6));

        return Money::roundUpTo(max(1, $minor), $stepCents);
    }

    public static function blockPriceFor(Tenant $tenant): ?int
    {
        return self::blockPriceCents($tenant->currency(), $tenant->market?->roundingCents() ?? 1);
    }

    /** @return array{cost_usd_per_1000: float, attachment_cost_usd_per_gb: float, markup_pct: float, block_size: int, data_block_bytes: int} */
    public static function settings(): array
    {
        return [
            'cost_usd_per_1000' => self::costUsdPer1000(),
            'attachment_cost_usd_per_gb' => self::attachmentCostUsdPerGb(),
            'markup_pct' => self::markupPct(),
            'block_size' => self::BLOCK_SIZE,
            'data_block_bytes' => self::DATA_BLOCK_BYTES,
        ];
    }

    /** @param  array{cost_usd_per_1000?: mixed, attachment_cost_usd_per_gb?: mixed, markup_pct?: mixed}  $values */
    public static function store(array $values): void
    {
        if (array_key_exists('cost_usd_per_1000', $values) && is_numeric($values['cost_usd_per_1000'])) {
            Setting::set(self::KEY_COST_USD_PER_1000, (string) max(0, (float) $values['cost_usd_per_1000']));
        }

        if (array_key_exists('attachment_cost_usd_per_gb', $values) && is_numeric($values['attachment_cost_usd_per_gb'])) {
            Setting::set(self::KEY_ATTACHMENT_COST_USD_PER_GB, (string) max(0, (float) $values['attachment_cost_usd_per_gb']));
        }

        if (array_key_exists('markup_pct', $values) && is_numeric($values['markup_pct'])) {
            Setting::set(self::KEY_MARKUP_PCT, (string) max(0, (float) $values['markup_pct']));
        }
    }
}
