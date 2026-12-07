<?php

namespace App\Services\Prospecting;

use App\Models\Setting;

/**
 * The CNPJá API key, set in the Back Office (Integrations → Prospecting).
 *
 * One key for the whole platform: CNPJá bills one cached query per record a
 * search returns, to the platform's account; workspaces pay the platform per
 * business delivered (ProspectingBilling).
 */
class ProspectingConfig
{
    public const KEY_CNPJA_API_KEY = 'prospecting.cnpja_api_key';

    /** Price of one business found, BRL cents, set in the Back Office. */
    public const KEY_PRICE_CENTS = 'prospecting.price_cents';

    /** The CNPJá plan's monthly quota of cached queries. */
    public const KEY_CNPJA_MONTHLY_QUOTA = 'prospecting.cnpja_monthly_quota';

    /** Day of the month (1–28) the CNPJá quota renews. */
    public const KEY_CNPJA_RENEWAL_DAY = 'prospecting.cnpja_renewal_day';

    public static function cnpjaApiKey(): ?string
    {
        return Setting::get(self::KEY_CNPJA_API_KEY) ?: null;
    }

    /** In the platform's base currency; convert per market with ProspectingBilling. */
    public static function basePriceCents(): int
    {
        $stored = Setting::get(self::KEY_PRICE_CENTS);

        return max(0, (int) ($stored !== null && $stored !== '' ? $stored : config('prospecting.price_cents', 0)));
    }

    public static function enabled(): bool
    {
        return (bool) config('prospecting.enabled', false);
    }

    /** Whether the CNPJ half can run. Overture needs no credential. */
    public static function cnpjAvailable(): bool
    {
        return self::cnpjaApiKey() !== null;
    }

    public static function cnpjaMonthlyQuota(): int
    {
        $stored = Setting::get(self::KEY_CNPJA_MONTHLY_QUOTA);

        return max(0, (int) ($stored !== null && $stored !== '' ? $stored : config('prospecting.cnpja.monthly_quota', 50000)));
    }

    /**
     * Clamped to 28: a renewal on the 31st has no day to land on in most
     * months, and CNPJá's own date is the one to copy here, not to second-guess.
     */
    public static function cnpjaRenewalDay(): int
    {
        $stored = Setting::get(self::KEY_CNPJA_RENEWAL_DAY);
        $day = (int) ($stored !== null && $stored !== '' ? $stored : config('prospecting.cnpja.renewal_day', 1));

        return min(28, max(1, $day));
    }
}
