<?php

namespace App\Services\Insights;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status;
use App\Enums\Conversation\Type;
use App\Enums\Insights\ConversationType;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\ValueSource;
use App\Exceptions\Billing\CreditExhaustedException;
use App\Exceptions\Insights\InsightReadingException;
use App\Exceptions\UserFacingException;
use App\Jobs\AnalyzeConversationInsight;
use App\Models\ContactInsight;
use App\Models\Conversation;
use App\Models\ConversationInsight;
use App\Models\InsightSetting;
use App\Models\Tenant;
use App\Services\Billing\SubscriptionGate;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads one conversation with the workspace's AI analyst and stores what it
 * found. Used two ways: on its own when a conversation is resolved (the
 * continuous reports), and conversation by conversation by an "Analisar agora"
 * run (InsightAuditService) — the same reading, so a run reuses what the
 * continuous side already paid for.
 *
 * ── The model fills a form; the code decides ──
 *
 * Every answer is checked before it is kept (InsightAnswers): codes off the
 * closed lists, issues without proof, attendants who did not write in the
 * thread. And the one thing the database knows for certain is never left to
 * the model: a payment the platform confirmed in this conversation makes it a
 * sale, at the recorded amount, whatever the chat looked like.
 *
 * ── Reuse ──
 *
 * A reading is stored under a key made of the conversation, its last message,
 * the prompt version and the hash of the business fields, agent instructions
 * and knowledge. The same key next time is the same answer, for free.
 */
class ConversationAnalyzer
{
    /** Delay before a resolved conversation is read — the closing message lands first. */
    public const DELAY_SECONDS = 120;

    private const LANGUAGES = [
        'pt_BR' => 'Brazilian Portuguese',
        'pt' => 'Portuguese',
        'en' => 'English',
        'id' => 'Indonesian',
        'es' => 'Spanish',
    ];

    public function __construct(
        private readonly InsightAnalyst $analyst,
        private readonly SubscriptionGate $gate,
    ) {}

    /**
     * Queue the analysis of a conversation that has just been resolved, when
     * its workspace has the continuous reports on. Called from
     * ConversationObserver — cheap on purpose, and never throws: closing a
     * conversation must not fail over a report.
     */
    public static function queue(Conversation $conversation): void
    {
        try {
            if (! self::kindIsAnalysable($conversation)) {
                return;
            }

            $tenantId = $conversation->getRelationValue('connection')?->tenant_id
                ?? $conversation->connection()->value('tenant_id');

            if (! $tenantId || ! InsightSetting::where('tenant_id', $tenantId)->where('enabled', true)->exists()) {
                return;
            }

            AnalyzeConversationInsight::dispatch($conversation->id)
                ->onQueue(config('insights.queue'))
                ->delay(now()->addSeconds(self::DELAY_SECONDS));
        } catch (\Throwable $e) {
            Log::warning('ConversationAnalyzer: could not queue the analysis', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Groups have nobody assigned and no sale to lose; e-mail is a shared
     * inbox. Neither is ever read.
     */
    public static function kindIsAnalysable(Conversation $conversation): bool
    {
        if ($conversation->type === Type::Group) {
            return false;
        }

        $channel = $conversation->getRelationValue('connection')?->channel
            ?? $conversation->connection()->value('channel');

        $channel = $channel instanceof Channel ? $channel : Channel::tryFrom((string) $channel);

        return $channel !== null && $channel !== Channel::Email;
    }

    /**
     * The continuous side: a resolved conversation, read once. Returns null
     * when there was nothing to do — reports off, the business not described,
     * resolved before the switch, a thread nobody wrote in.
     *
     * @throws CreditExhaustedException a rented key with an empty balance (the sweep tries later)
     * @throws \Throwable a hub failure, for the job to retry
     */
    public function analyze(Conversation $conversation): ?ConversationInsight
    {
        $conversation->loadMissing(['connection.tenant.market', 'contact']);
        $tenant = $conversation->connection?->tenant;

        if ($tenant === null || $conversation->status !== Status::Resolved) {
            return null;
        }

        $setting = $this->readySetting($tenant);

        if ($setting === null || ! $setting->enabled) {
            return null;
        }

        // Only what was resolved after the reports were switched on — never
        // the workspace's history (see SweepConversationInsights).
        if ($setting->enabled_at && $conversation->resolved_at && $conversation->resolved_at->lessThan($setting->enabled_at)) {
            return null;
        }

        return $this->read($conversation, $setting)['insight'];
    }

    /**
     * The setting, when the analysis can run at all: the feature, a key, and
     * the business described. Without that last one the analyst cannot tell
     * a lost sale from a question, so nothing runs.
     */
    public function readySetting(Tenant $tenant): ?InsightSetting
    {
        if (! $this->switchedOn($tenant)) {
            return null;
        }

        try {
            $setting = $this->analyst->assertReady($tenant);
        } catch (UserFacingException) {
            return null;
        }

        return filled(trim((string) $setting->business_description)) ? $setting : null;
    }

    /**
     * Read one conversation, or reuse its stored reading when nothing changed.
     * Any status: an "Analisar agora" run reads open and waiting conversations
     * too.
     *
     * @return array{insight: ?ConversationInsight, reused: bool}
     *
     * @throws CreditExhaustedException
     * @throws \Throwable
     */
    public function read(Conversation $conversation, InsightSetting $setting): array
    {
        $conversation->loadMissing(['connection.tenant.market', 'contact']);
        $tenant = $conversation->connection->tenant;

        if (! self::kindIsAnalysable($conversation)) {
            return ['insight' => null, 'reused' => false];
        }

        $timezone = $tenant->displayTimezone();
        $transcript = ConversationTranscript::for($conversation, $timezone);

        // A thread the customer never wrote in has nothing to review.
        if ($transcript->incoming === 0) {
            return ['insight' => null, 'reused' => false];
        }

        $cacheKey = hash('sha256', $conversation->id.'|'.$transcript->lastMessageId.'|'.$this->analyst->rulesHash($setting));
        $existing = ConversationInsight::where('conversation_id', $conversation->id)->first();

        if ($existing?->status === ConversationInsight::STATUS_DONE && $existing->cache_key === $cacheKey) {
            return ['insight' => $existing, 'reused' => true];
        }

        // The same conversation, under the same rules, failed for a reason
        // about its content less than a day ago: asking again gets the same
        // answer at the same price (Dec 3: one chat was read 24 times). A new
        // message or a change to the rules changes the key and lets it through.
        if ($existing?->status === ConversationInsight::STATUS_FAILED
            && $existing->cache_key === $cacheKey
            && $existing->analyzed_at?->greaterThan(now()->subDay())) {
            throw InsightReadingException::content((string) $existing->error, 'This conversation could not be read a short while ago and has not changed since.');
        }

        $fail = function (string $reason, string $message) use ($conversation, $cacheKey) {
            self::markFailed($conversation->id, $reason, $cacheKey);

            return InsightReadingException::content($reason, $message);
        };

        $currency = $tenant->currency();
        $recordedCents = (int) DB::table('sales')
            ->where('tenant_id', $tenant->id)
            ->where('conversation_id', $conversation->id)
            ->where('currency', $currency)
            ->sum('amount_cents');

        $metrics = ConversationMetrics::for($conversation);
        $message = $this->message($conversation, $transcript, $metrics, $recordedCents, $currency, $timezone);

        $startedAt = microtime(true);
        $options = self::reviewOptions();
        $run = $this->analyst->run($setting, $message, 'conversation_review', 120, $options);
        $answer = InsightAnswers::decode($run['text']);
        $readable = fn (?array $answer) => $answer !== null && InsightAnswers::isReview($answer);

        // Not retried: the model's decision about this conversation, and the
        // hub already tried the provider's fallback model before saying so.
        if ($run['stop_reason'] === 'refusal') {
            throw $fail('refused', 'The AI model refused to review this conversation.');
        }

        // One more try only where it can change the outcome:
        // - cut at the token limit: again, with room to finish;
        // - not held to a schema (the provider would not take it) and the reply
        //   did not parse: a model that wandered once usually does not twice.
        // With the schema, a reply that does not parse is not retried — the
        // schema already made the shape the provider's job. Never more than
        // one: each try is paid. And only while the job has time for it.
        if (! $readable($answer)) {
            $cut = $run['stop_reason'] === 'max_tokens';
            $worthAnother = $cut || ! $run['structured'];

            Log::warning('ConversationAnalyzer: the analyst did not answer in the expected format', [
                'conversation_id' => $conversation->id,
                'hub_run_id' => $run['hub_run_id'],
                'stop_reason' => $run['stop_reason'],
                'structured' => $run['structured'],
                'retrying' => $worthAnother,
            ]);

            if (! $worthAnother || microtime(true) - $startedAt > self::RETRY_WITHIN_SECONDS) {
                throw $cut
                    ? $fail('answer_cut', 'The AI answer was cut at its length limit.')
                    : $fail('unreadable_answer', 'The reports analyst returned no structured answer.');
            }

            if ($cut) {
                $options['max_tokens'] = (int) config('insights.hub.review_max_tokens_retry', 16000);
            }

            $first = $run;
            $run = $this->analyst->run($setting, $message, 'conversation_review', 120, $options);
            $run = self::addUsage($run, $first);
            $answer = InsightAnswers::decode($run['text']);

            if ($run['stop_reason'] === 'refusal') {
                throw $fail('refused', 'The AI model refused to review this conversation.');
            }

            if (! $readable($answer)) {
                throw $run['stop_reason'] === 'max_tokens'
                    ? $fail('answer_cut', 'The AI answer was cut at its length limit.')
                    : $fail('unreadable_answer', 'The reports analyst returned no structured answer.');
            }
        }

        // The run is paid: an answer that breaks the cleaning or the storing is
        // a failed reading of this conversation, never a reason to pay again.
        try {
            $insight = $this->store($conversation, $tenant, $setting, $transcript, $answer, $run, $recordedCents, $currency, $cacheKey);
        } catch (\Throwable $e) {
            Log::error('ConversationAnalyzer: a paid answer could not be stored', [
                'conversation_id' => $conversation->id,
                'hub_run_id' => $run['hub_run_id'],
                'error' => $e->getMessage(),
            ]);

            throw $fail('unreadable_answer', 'The answer could not be stored: '.$e->getMessage());
        }

        return ['insight' => $insight, 'reused' => false];
    }

    /**
     * A second try starts only this soon after the first began, so the two
     * fit inside the reading jobs' 280 s timeout (two hub calls of up to 120 s).
     */
    private const RETRY_WITHIN_SECONDS = 140;

    /**
     * Per-run settings of a conversation review: the schema the answer must
     * follow, low effort (it fills a form) and its token ceiling.
     *
     * @return array{response_format: array<string, mixed>, effort: ?string, max_tokens: int}
     */
    public static function reviewOptions(): array
    {
        return [
            'response_format' => InsightSchemas::review(),
            'effort' => config('insights.hub.review_effort') ?: null,
            'max_tokens' => (int) config('insights.hub.review_max_tokens', 8000),
        ];
    }

    /**
     * Mark a conversation whose analysis failed for good, so a report can say
     * how many were left out rather than silently counting fewer.
     */
    /**
     * @param  ?string  $cacheKey  set for a failure about the content, so the same conversation under
     *                             the same rules is not paid for again (see read())
     */
    public static function markFailed(int $conversationId, string $reason, ?string $cacheKey = null): ?ConversationInsight
    {
        $conversation = Conversation::with('connection')->find($conversationId);

        if ($conversation === null || $conversation->connection === null) {
            return null;
        }

        return ConversationInsight::updateOrCreate(
            ['conversation_id' => $conversation->id],
            [
                'tenant_id' => $conversation->connection->tenant_id,
                'connection_id' => $conversation->connection_id,
                'contact_id' => $conversation->contact_id,
                'status' => ConversationInsight::STATUS_FAILED,
                'error' => mb_substr($reason, 0, 500),
                'cache_key' => $cacheKey,
                'resolved_at' => $conversation->resolved_at ?? $conversation->last_message_at ?? now(),
                'analyzed_at' => now(),
            ],
        );
    }

    public function switchedOn(Tenant $tenant): bool
    {
        return ! config('services.billing.enforce') || $this->gate->feature($tenant, 'ai_insights');
    }

    public static function languageFor(?string $locale): string
    {
        $locale = (string) $locale;

        return self::LANGUAGES[$locale] ?? self::LANGUAGES[strtok($locale, '_-') ?: ''] ?? 'English';
    }

    /** The run's message: a header, the figures code measured, then the transcript. */
    private function message(
        Conversation $conversation,
        ConversationTranscript $transcript,
        array $metrics,
        int $recordedCents,
        string $currency,
        string $timezone,
    ): string {
        $channel = $conversation->connection?->channel?->value ?? 'unknown';

        $sales = $recordedCents > 0
            ? 'A payment of '.Money::format($recordedCents, $currency).' was confirmed by the platform in this conversation. It is a sale.'
            : 'No payment was recorded by the platform in this conversation (a sale may still have been closed outside it).';

        $people = $transcript->agents === []
            ? 'No human attendant wrote in this conversation — return "attendants": [].'
            : 'Human attendants who wrote: '.implode(', ', array_map(
                fn ($id, $agent) => "{$agent['name']} (id {$id})",
                array_keys($transcript->agents),
                $transcript->agents,
            )).'.';

        $cut = $transcript->cut ? "\nThe transcript is too long and was cut in the middle; say so if it matters." : '';

        return "CONVERSATION REVIEW\n"
            ."Conversation {$conversation->id} · channel {$channel} · time zone {$timezone}\n\n"
            ."Facts from the system (trust these over your reading of the chat):\n"
            ."- {$sales}\n"
            ."- {$people}\n"
            .ConversationMetrics::header($metrics)
            .$cut
            ."\n\nTranscript:\n----\n{$transcript->text}\n----"
            // Also in the analyst's instructions; repeated here so the answer's
            // language never depends on the agent update having reached the
            // hub (on Dec 3 it had not, and the answers came back in English).
            ."\n\nWrite every text field in ".self::languageFor($conversation->connection?->tenant?->market?->default_locale).'; quotes stay exactly as written.';
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $run
     */
    private function store(
        Conversation $conversation,
        Tenant $tenant,
        InsightSetting $setting,
        ConversationTranscript $transcript,
        array $answer,
        array $run,
        int $recordedCents,
        string $currency,
        string $cacheKey,
    ): ConversationInsight {
        $clean = InsightAnswers::clean($answer, $transcript);

        $type = $clean['conversation_type'];
        $outcome = $clean['outcome'];
        $lostReason = $clean['lost_reason'];
        $source = 'ai';
        $value = $clean['estimated_value_cents'];
        $valueSource = $value ? $clean['value_source'] : ValueSource::None;

        // The ledger outranks the model, both ways it can disagree.
        if ($recordedCents > 0) {
            $type = $type === ConversationType::Support ? ConversationType::SaleAndSupport : ($type === ConversationType::SaleAndSupport ? $type : ConversationType::Sale);
            $outcome = Outcome::Won;
            $lostReason = LostReason::None;
            $source = 'ledger';
            $value = $recordedCents;
            $valueSource = ValueSource::SaidInChat;
        }

        if ($outcome === Outcome::NotASale) {
            $value = null;
            $valueSource = ValueSource::None;
        } elseif ($value === null && in_array($outcome, [Outcome::Lost, Outcome::Open], true) && $setting->average_ticket_cents) {
            // No price was said: the business's typical sale is the honest
            // estimate, and the report says where the figure came from.
            $value = (int) $setting->average_ticket_cents;
            $valueSource = ValueSource::TypicalSaleValue;
        } elseif ($value !== null && $valueSource === ValueSource::None) {
            $valueSource = ValueSource::SaidInChat;
        }

        $resolvedAt = $conversation->resolved_at ?? $conversation->last_message_at ?? now();

        return DB::transaction(function () use ($conversation, $tenant, $transcript, $clean, $run, $recordedCents, $currency, $cacheKey, $type, $outcome, $lostReason, $source, $value, $valueSource, $resolvedAt) {
            $insight = ConversationInsight::updateOrCreate(
                ['conversation_id' => $conversation->id],
                [
                    'tenant_id' => $tenant->id,
                    'connection_id' => $conversation->connection_id,
                    'contact_id' => $conversation->contact_id,
                    'status' => ConversationInsight::STATUS_DONE,
                    'analyzed_up_to_message_id' => $transcript->lastMessageId,
                    'customer_intent' => $clean['customer_intent'],
                    'conversation_type' => $type,
                    'outcome' => $outcome,
                    'outcome_source' => $source,
                    'lost_reason' => $outcome === Outcome::Lost ? $lostReason : null,
                    'lost_reason_detail' => null,
                    'estimated_value_cents' => $value,
                    'value_source' => $valueSource,
                    'resolved' => $clean['resolved'],
                    'customer_asked_for_human' => $clean['customer_asked_for_human'],
                    'handoff_done' => $clean['handoff_done'],
                    'recorded_sales_cents' => $recordedCents > 0 ? $recordedCents : null,
                    'currency' => $currency,
                    'summary' => $clean['summary'],
                    'suggested_follow_up' => $outcome === Outcome::Open ? $clean['suggested_follow_up'] : null,
                    'sentiment_at_end' => $clean['sentiment_at_end'],
                    'confidence' => $clean['confidence'],
                    'issues_dropped' => $clean['issues_dropped'],
                    'transcript_cut' => $transcript->cut,
                    'cache_key' => $cacheKey,
                    'error' => null,
                    'hub_run_id' => $run['hub_run_id'],
                    'model' => $run['model'],
                    'prompt_version' => InsightAnalyst::PROMPT_VERSION,
                    'cost_usd' => $run['cost_usd'],
                    'input_tokens' => $run['input_tokens'] ?? 0,
                    'cached_input_tokens' => $run['cached_input_tokens'] ?? 0,
                    'output_tokens' => $run['output_tokens'] ?? 0,
                    'resolved_at' => $resolvedAt,
                    'analyzed_at' => now(),
                ],
            );

            // Rewritten whole: a conversation read again is one new reading,
            // not a second opinion added to the first.
            $insight->issues()->delete();
            $insight->agents()->delete();

            foreach ($clean['issues'] as $issue) {
                $insight->issues()->create($issue + [
                    'tenant_id' => $tenant->id,
                    'conversation_id' => $conversation->id,
                ]);
            }

            foreach ($clean['attendants'] as $agent) {
                $insight->agents()->create([
                    'tenant_id' => $tenant->id,
                    'conversation_id' => $conversation->id,
                    'user_id' => $agent['user_id'],
                    'messages_count' => $transcript->agents[$agent['user_id']]['messages'] ?? 0,
                    'score' => $agent['score'],
                    'strengths' => $agent['strengths'],
                    'improvements' => $agent['improvements'],
                    'evidence' => $agent['evidence'],
                    'resolved_at' => $resolvedAt,
                ]);
            }

            if ($conversation->contact_id && ! $conversation->contact?->is_group) {
                $this->mergeProfile($tenant, (int) $conversation->contact_id, $conversation->id, $clean['customer'], $outcome);
            }

            return $insight;
        });
    }

    /** @param  array<string, mixed>  $run */
    private static function addUsage(array $run, array $earlier): array
    {
        foreach (['input_tokens', 'cached_input_tokens', 'output_tokens'] as $key) {
            $run[$key] = (int) ($run[$key] ?? 0) + (int) ($earlier[$key] ?? 0);
        }

        $run['cost_usd'] = $run['cost_usd'] === null && $earlier['cost_usd'] === null
            ? null
            : (float) ($run['cost_usd'] ?? 0) + (float) ($earlier['cost_usd'] ?? 0);

        return $run;
    }

    /**
     * Fold this conversation's reading of the customer into their profile.
     *
     * The newest reading wins for how they like to be talked to (people do
     * change, and the latest conversation is the best evidence); interests and
     * objections accumulate, newest first.
     *
     * @param  array{tone: ?string, detail: ?string, interests: list<string>, objections: list<string>, notes: ?string}  $reading
     */
    private function mergeProfile(Tenant $tenant, int $contactId, int $conversationId, array $reading, Outcome $outcome): void
    {
        $row = ContactInsight::firstOrNew(['contact_id' => $contactId], ['tenant_id' => $tenant->id]);
        $profile = $row->profile ?? [];
        $isNewConversation = (int) $row->last_conversation_id !== $conversationId;

        $merge = function (array $newer, array $older): array {
            $seen = [];
            $out = [];

            foreach (array_merge($newer, $older) as $item) {
                $key = mb_strtolower(trim((string) $item));

                if ($key === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $out[] = (string) $item;
            }

            return array_slice($out, 0, 8);
        };

        $outcomes = $profile['outcomes'] ?? [];

        if ($isNewConversation && $outcome !== Outcome::NotASale) {
            $outcomes[$outcome->value] = (int) ($outcomes[$outcome->value] ?? 0) + 1;
        }

        $row->tenant_id = $tenant->id;
        $row->profile = [
            'tone' => $reading['tone'] ?? ($profile['tone'] ?? null),
            'detail' => $reading['detail'] ?? ($profile['detail'] ?? null),
            'interests' => $merge($reading['interests'], $profile['interests'] ?? []),
            'objections' => $merge($reading['objections'], $profile['objections'] ?? []),
            'notes' => $reading['notes'] ?? ($profile['notes'] ?? null),
            'outcomes' => $outcomes,
        ];

        if ($isNewConversation) {
            $row->conversations_analyzed = (int) $row->conversations_analyzed + 1;
        }

        $row->last_conversation_id = $conversationId;
        $row->save();
    }
}
