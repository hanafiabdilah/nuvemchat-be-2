<?php

namespace App\Services\Prospecting;

use App\Models\Setting;

/**
 * The CNPJá API key, set in the Back Office (Integrations → Prospecting).
 *
 * One key for the whole platform: CNPJá bills credits per record returned,
 * and while prospecting is not priced the platform is the one paying.
 */
class ProspectingConfig
{
    public const KEY_CNPJA_API_KEY = 'prospecting.cnpja_api_key';

    /** Price of one business found, BRL cents, set in the Back Office. */
    public const KEY_PRICE_CENTS = 'prospecting.price_cents';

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
}
