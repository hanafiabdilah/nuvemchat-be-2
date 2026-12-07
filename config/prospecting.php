<?php

/*
|--------------------------------------------------------------------------
| Prospecting — finding new customers by segment and city
|--------------------------------------------------------------------------
|
| Two sources searched side by side and merged into one list:
|
|  - the Receita Federal company register (CNPJ), read through the CNPJá API
|    with a key set in the Back Office (Integrations → Prospecting);
|  - Overture Maps Places, an open dataset read with the DuckDB CLI straight
|    from its public bucket — places with no CNPJ come from here.
|
| Each business's own website is then read for its WhatsApp and social
| profiles. Google is deliberately not a source: its terms forbid storing
| Places content, and searching it with a robot is what Google sued SerpApi for.
|
*/

return [

    // Kill switch. Off, the page says the feature is unavailable and no search
    // can start; prospects already found stay readable.
    'enabled' => (bool) env('PROSPECTING_ENABLED', false),

    // Where search jobs run. `default` needs no ops step.
    'queue' => env('PROSPECTING_QUEUE', 'default'),

    // Where website reads run: one job per business with a website, so a
    // search for a few thousand businesses is a few thousand jobs of up to
    // ~80 s each. On `default` they would queue in front of AI replies —
    // give them a worker of their own (PROSPECTING_CRAWL_QUEUE=prospecting)
    // before workspaces run big searches.
    'crawl_queue' => env('PROSPECTING_CRAWL_QUEUE', env('PROSPECTING_QUEUE', 'default')),

    // How many businesses one search may ask for. The workspace chooses its
    // own number in the form (and pays for what it gets); this is only the
    // technical ceiling a single search is allowed to read and crawl.
    'max_results' => (int) env('PROSPECTING_MAX_RESULTS', 5000),
    'default_results' => 100,

    // Price of one business found, in the platform's base currency (BRL
    // cents), charged to the prepaid balance and converted for other markets.
    // The Back Office setting (prospecting.price_cents) overrides it. 0 = free.
    'price_cents' => (int) env('PROSPECTING_PRICE_CENTS', 10),

    'cnpja' => [
        'base_url' => env('CNPJA_BASE_URL', 'https://api.cnpja.com'),
        'page_size' => 100,
        // Pages read per query beyond what the search's own cap needs (a
        // chain's branches share one business, so a page can hold fewer
        // businesses than records). Every record those pages return is
        // billed: one cached query per record, at least one per page
        // (CNPJá Metering Rules, 2026-12-01).
        'extra_pages' => 2,
        'timeout' => 25,
        // Seconds all of a search's CNPJá pages may take together. A big cap
        // stops here with a warning rather than outliving its job; whatever
        // it did not deliver is refunded like any shortfall.
        'time_budget' => (int) env('CNPJA_TIME_BUDGET', 110),

        // The CNPJá plan's monthly quota of cached queries — the only kind a
        // search spends — and the day of the month it renews. CNPJá's API has
        // no endpoint for the quota left, so the Back Office adds up what the
        // searches themselves recorded (CnpjaUsage) against these numbers.
        // Both are edited in Back Office → Integrations → Prospecting.
        'monthly_quota' => (int) env('CNPJA_MONTHLY_QUOTA', 50000),
        'renewal_day' => (int) env('CNPJA_RENEWAL_DAY', 1),
        // Share of the quota at which the Health page turns yellow.
        'warn_pct' => 80,
    ],

    'overture' => [
        // The DuckDB CLI. Must be 1.1 or newer; the image needs it installed.
        'duckdb_path' => env('DUCKDB_PATH', 'duckdb'),
        // Overture publishes a release a month and keeps only the recent
        // ones; an old identifier stops resolving and the search falls back
        // to CNPJ alone (with a warning on the search).
        'release' => env('OVERTURE_RELEASE', '2026-11-18.0'),
        'bucket' => env('OVERTURE_BUCKET', 's3://overturemaps-us-west-2/release'),
        'region' => env('OVERTURE_REGION', 'us-west-2'),
        'timeout' => (int) env('OVERTURE_TIMEOUT', 150),
        'memory_limit' => env('OVERTURE_MEMORY_LIMIT', '768MB'),
        'threads' => (int) env('OVERTURE_THREADS', 2),
        // Rows read per search before merging, as a multiple of the result cap.
        'oversample' => 3,
    ],

    'crawl' => [
        // Pages read on one website: the home page plus the ones whose link
        // says contact, units, about…
        'max_pages' => 6,
        'timeout' => 8,
        'connect_timeout' => 5,
        'max_bytes' => 1_500_000,
        'user_agent' => env('PROSPECTING_USER_AGENT', 'PinglyBot/1.0 (+https://pingly.com.br)'),
    ],
];
