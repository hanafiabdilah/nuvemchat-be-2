<?php

namespace App\Services\FeedSpark;

use App\Models\Setting;

/**
 * The Feed Spark partner credential, set in the Back Office (Integrations →
 * Feed Spark).
 *
 * One key for the whole platform: Feed Spark knows Pingly as one partner, and
 * every person who opens Feed Spark from the dashboard is an account under that
 * partner, keyed by their Pingly user id (`externalId`). The key is a server
 * secret — it never reaches the dashboard, not even masked beyond a preview.
 */
class FeedSparkConfig
{
    public const KEY_BASE_URL = 'feed_spark.base_url';

    /** The partner API key (`fsp_…`), shown by Feed Spark exactly once. */
    public const KEY_API_KEY = 'feed_spark.api_key';

    public const DEFAULT_BASE_URL = 'https://creator.awenhub.com.br/api/partner/v1';

    /** Feed Spark credits are held in reais, whatever the workspace's market. */
    public const CURRENCY = 'BRL';

    /** Feed Spark refuses a single transfer above R$ 10.000. */
    public const MAX_TRANSFER_CENTS = 1_000_000;

    public const MIN_TRANSFER_CENTS = 100;

    public static function baseUrl(): string
    {
        $url = Setting::get(self::KEY_BASE_URL) ?: self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }

    public static function apiKey(): ?string
    {
        return Setting::get(self::KEY_API_KEY) ?: null;
    }

    public static function configured(): bool
    {
        return self::apiKey() !== null;
    }

    /**
     * The page Feed Spark's "Adicionar crédito no Pingly" button opens. Sent to
     * the Feed Spark team once, by hand — which is why the Back Office shows it
     * read-only beside the key: a value retyped from memory is a value typed
     * wrong.
     */
    public static function rechargeUrl(): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');

        return $base.'/feed-spark';
    }
}
