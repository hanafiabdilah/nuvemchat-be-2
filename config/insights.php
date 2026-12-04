<?php

/*
|--------------------------------------------------------------------------
| AI reports — "Analisar agora"
|--------------------------------------------------------------------------
|
| An on-demand run reads every conversation of a period with the
| workspace's AI analyst (App\Services\Insights\InsightAuditService).
|
*/

return [

    // Which queue the readings run on. ⚠️ `default` also carries the AI agent's
    // replies to customers: a run keeps at most `parallel` readings in flight
    // so it never floods it, but a dedicated worker (`--queue=insights`) is
    // what keeps a 300-conversation run from slowing anybody's bot down.
    'queue' => env('INSIGHTS_QUEUE', 'default'),

    // Readings in flight per run. Each one is a single hub call of 10–20 s.
    'parallel' => (int) env('INSIGHTS_PARALLEL', 5),

    // Guards, from the brief: one run per workspace at a time, at most this
    // many conversations and this many days per run.
    'max_conversations' => (int) env('INSIGHTS_MAX_CONVERSATIONS', 300),
    'max_days' => (int) env('INSIGHTS_MAX_DAYS', 31),

    // Characters of transcript sent per conversation. The hub takes a 2 MB
    // body since Dec 2026 (~100 KB before), so the limit now is the model's
    // context, not the request: 250,000 characters of Portuguese is about
    // 70,000 tokens, which leaves room for the agents' instructions and
    // knowledge on the analyst (up to ~140,000 tokens more) inside a 200k
    // context. Past it, the start and the most recent part are kept and the
    // middle is marked cut.
    'max_transcript_chars' => (int) env('INSIGHTS_MAX_TRANSCRIPT_CHARS', 250000),

    // Per-run settings the hub accepts since Dec 2026. Off = every run goes
    // like before (shape asked for in the prompt, the agent's own limits).
    'hub' => [
        'run_options' => (bool) env('INSIGHTS_HUB_RUN_OPTIONS', true),

        // conversation.channel of the analyst's runs: no customer behind them.
        'channel' => env('INSIGHTS_HUB_CHANNEL', 'internal'),

        // Reading one conversation is filling a form: low effort. The period
        // report weighs everything at once: high. Max tokens per kind; a
        // review cut at its limit is retried once with `review_max_tokens_retry`.
        'review_effort' => env('INSIGHTS_REVIEW_EFFORT', 'low'),
        'review_max_tokens' => (int) env('INSIGHTS_REVIEW_MAX_TOKENS', 8000),
        'review_max_tokens_retry' => (int) env('INSIGHTS_REVIEW_MAX_TOKENS_RETRY', 16000),
        // High effort thinks before it writes, and thinking counts toward the
        // limit: 32,000 leaves room for both. Only what is produced is billed.
        // The hub has no HTTP timeout of its own, so ours is the one that
        // ends a report call — below FinishInsightAudit::$timeout (600 s).
        'report_effort' => env('INSIGHTS_REPORT_EFFORT', 'high'),
        'report_max_tokens' => (int) env('INSIGHTS_REPORT_MAX_TOKENS', 32000),
        'report_timeout' => (int) env('INSIGHTS_REPORT_TIMEOUT', 540),
        'summary_effort' => env('INSIGHTS_SUMMARY_EFFORT', 'medium'),
        'summary_max_tokens' => (int) env('INSIGHTS_SUMMARY_MAX_TOKENS', 6000),
    ],

    // For the preview's estimate only — measured figures replace these on the
    // report itself (the real cost is the sum of what each run reported).
    'estimate' => [
        'seconds_per_conversation' => 15,
        'output_tokens_per_conversation' => 1500,
        'report_input_tokens' => 15000,
        'report_output_tokens' => 3000,
        // Share of the input price charged for input read from the provider's
        // cache. Varies by provider; 10% is Anthropic's and OpenAI's ballpark.
        'cached_input_price_share' => 0.1,
    ],

];
