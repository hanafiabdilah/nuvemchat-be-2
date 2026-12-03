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

    // Characters of transcript sent per conversation. The brief asks for
    // ~100,000 tokens (≈ 320,000); the hub refuses a request body over ~100 KB
    // (413), and json_encode escapes every accented letter to six bytes, so
    // until the hub raises its limit this stays well under it. Past it, the
    // start and the most recent part are kept and the middle is marked cut.
    'max_transcript_chars' => (int) env('INSIGHTS_MAX_TRANSCRIPT_CHARS', 50000),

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
