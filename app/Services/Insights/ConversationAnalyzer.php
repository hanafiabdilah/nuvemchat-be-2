<?php

namespace App\Services\Insights;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status;
use App\Enums\Conversation\Type;
use App\Enums\Insights\Intent;
use App\Enums\Insights\LostReason;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\ServiceArea;
use App\Exceptions\Billing\CreditExhaustedException;
use App\Exceptions\UserFacingException;
use App\Jobs\AnalyzeConversationInsight;
use App\Models\ContactInsight;
use App\Models\Conversation;
use App\Models\ConversationInsight;
use App\Models\InsightSetting;
use App\Models\Tenant;
use App\Services\Billing\SubscriptionGate;
use App\Services\Flow\PaymentNodes;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads one resolved conversation with the workspace's AI analyst and stores
 * what it found.
 *
 * ── The model fills a form; the code decides ──
 *
 * Everything the model answers is checked here before it is kept: codes off
 * the closed lists, attendants who did not write in the thread, evidence that
 * points at a message that does not exist, a quote longer than a quote. And
 * the one thing the database knows for certain is never left to the model: a
 * payment the platform confirmed in this conversation makes it a sale, at the
 * recorded amount, whatever the chat looked like.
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
     * its workspace has the reports on. Called from ConversationObserver —
     * cheap on purpose, and never throws: closing a conversation must not fail
     * over a report.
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

            AnalyzeConversationInsight::dispatch($conversation->id)->delay(now()->addSeconds(self::DELAY_SECONDS));
        } catch (\Throwable $e) {
            Log::warning('ConversationAnalyzer: could not queue the analysis', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Groups have nobody assigned and no sale to lose; e-mail is a shared
     * inbox that is never resolved. Neither is what these reports are about.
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
     * Read the conversation and store the result. Returns null when there was
     * nothing to do — reports off, nothing new since the last reading, a
     * thread with no exchange in it.
     *
     * @throws CreditExhaustedException a rented key with an empty balance (the sweep tries later)
     * @throws \Throwable a hub failure, for the job to retry
     */
    public function analyze(Conversation $conversation): ?ConversationInsight
    {
        $conversation->loadMissing(['connection.tenant.market', 'contact']);
        $tenant = $conversation->connection?->tenant;

        if ($tenant === null
            || $conversation->status !== Status::Resolved
            || ! self::kindIsAnalysable($conversation)
            || ! $this->switchedOn($tenant)) {
            return null;
        }

        try {
            $setting = $this->analyst->assertReady($tenant);
        } catch (UserFacingException) {
            return null;
        }

        // Only what was resolved after the reports were switched on — never
        // the workspace's history (see SweepConversationInsights).
        if (! $setting->enabled
            || ($setting->enabled_at && $conversation->resolved_at && $conversation->resolved_at->lessThan($setting->enabled_at))) {
            return null;
        }

        $transcript = ConversationTranscript::for($conversation);
        $existing = ConversationInsight::where('conversation_id', $conversation->id)->first();

        if ($existing?->status === ConversationInsight::STATUS_DONE
            && $transcript->lastMessageId !== null
            && (int) $existing->analyzed_up_to_message_id >= $transcript->lastMessageId) {
            return null;
        }

        // A thread where nobody answered, or nobody wrote in, has nothing to
        // review and nothing that could have been sold.
        if ($transcript->incoming === 0 || $transcript->outgoing === 0) {
            return null;
        }

        $currency = $tenant->currency();
        $recordedCents = (int) DB::table('sales')
            ->where('tenant_id', $tenant->id)
            ->where('conversation_id', $conversation->id)
            ->where('currency', $currency)
            ->sum('amount_cents');

        $run = $this->analyst->run(
            $setting,
            $this->prompt($setting, $tenant, $transcript, $recordedCents, $currency),
            'conversation_analysis',
        );

        $answer = InsightAnswers::decode($run['text']);

        if ($answer === null) {
            Log::warning('ConversationAnalyzer: the analyst did not answer in the expected format', [
                'conversation_id' => $conversation->id,
                'hub_run_id' => $run['hub_run_id'],
            ]);

            throw new \RuntimeException('The reports analyst returned no structured answer.');
        }

        return $this->store($conversation, $tenant, $setting, $transcript, $answer, $run, $recordedCents, $currency);
    }

    /**
     * Mark a conversation whose analysis failed for good, so the report can
     * say how many were left out rather than silently counting fewer.
     */
    public static function markFailed(int $conversationId, string $reason): void
    {
        $conversation = Conversation::with('connection')->find($conversationId);

        if ($conversation === null || $conversation->connection === null) {
            return;
        }

        ConversationInsight::updateOrCreate(
            ['conversation_id' => $conversation->id],
            [
                'tenant_id' => $conversation->connection->tenant_id,
                'connection_id' => $conversation->connection_id,
                'contact_id' => $conversation->contact_id,
                'status' => ConversationInsight::STATUS_FAILED,
                'error' => mb_substr($reason, 0, 500),
                'resolved_at' => $conversation->resolved_at ?? now(),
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

    private function prompt(InsightSetting $setting, Tenant $tenant, ConversationTranscript $transcript, int $recordedCents, string $currency): string
    {
        $language = self::languageFor($tenant->market?->default_locale);

        $business = implode("\n", array_filter([
            '- What it sells: '.(trim((string) $setting->business_description) ?: 'not described'),
            $setting->average_ticket_cents ? '- Typical sale: '.Money::format((int) $setting->average_ticket_cents, $currency) : null,
            filled($setting->sale_definition) ? '- What counts as a sale here: '.trim((string) $setting->sale_definition) : null,
            filled($setting->service_standards) ? '- What good service looks like here: '.trim((string) $setting->service_standards) : null,
        ]));

        $sales = $recordedCents > 0
            ? 'A payment of '.Money::format($recordedCents, $currency).' was confirmed by the platform in this conversation. It is a sale.'
            : 'No payment was recorded by the platform in this conversation (a sale may still have been closed outside it).';

        $agents = $transcript->agents === []
            ? 'No attendant wrote in this conversation — only the AI bot and automated messages. Return "agents": [].'
            : 'Attendants who wrote in this conversation (review only these ids): '
                .implode(', ', array_map(
                    fn ($id, $agent) => "{$agent['name']} (id {$id})",
                    array_keys($transcript->agents),
                    $transcript->agents,
                )).'.';

        $areas = implode(', ', ServiceArea::values());
        $reasons = implode(', ', LostReason::values());

        return <<<PROMPT
        [Automated analysis request. This is not a message from a customer and needs no conversational reply.]

        Analyse ONE finished conversation of this business and fill in the form below.

        The business:
        {$business}

        Facts from the system — trust these over your reading of the chat:
        - {$sales}
        - {$agents}

        Transcript. Each line is: #message id, [+minutes since the conversation started], author: text.
        ----
        {$transcript->text}
        ----

        Reply with ONE JSON object and nothing else:

        {"intent": "purchase", "outcome": "lost", "estimated_value": "150.00", "lost_reason": "price",
         "lost_reason_detail": "", "summary": "",
         "agents": [{"user_id": 5, "score": 3, "strengths": ["empathy"],
                     "improvements": [{"area": "closing", "tip": "", "message_id": 123}],
                     "evidence": [{"message_id": 123, "quote": ""}]}],
         "customer": {"tone": "informal", "detail": "brief", "interests": [], "objections": [], "notes": ""}}

        - "intent": "purchase" when the customer showed interest in buying something, "support" for help with
          something already bought, "question" for information only, "other" for anything else.
        - "outcome": for a purchase — "won" when the sale was closed, "lost" when the customer gave up or stopped
          answering after the offer, "open" when it was still being decided when the conversation ended. "none"
          when the intent was not a purchase.
        - "estimated_value": what this sale was or would have been worth, as digits with a dot for decimals, from
          prices said in the conversation; null when no price was discussed. Not for outcome "none".
        - "lost_reason": only when outcome is "lost" — one of: {$reasons}. "lost_reason_detail": one sentence on
          what happened.
        - "summary": two sentences on what the customer wanted and how it ended.
        - "agents": one entry per attendant id listed above, none for anybody else. "score" 1–5 for how well they
          served this customer (3 is adequate). "strengths": up to 3 areas they handled well. "improvements": up to
          3, each with the area, one concrete tip written to the attendant, and the message id it is about (or
          null). "evidence": up to 3 short exact quotes of their own messages that justify the score.
          Areas are one of: {$areas}. Judge response time from the minutes on each line.
        - "customer": how this customer likes to be talked to — "tone" formal | informal | neutral, "detail"
          brief | detailed — what they were interested in, what objections they raised, and one sentence of notes
          useful to whoever serves them next. null or [] when the chat does not show it.
        - Write every sentence (summary, details, tips, notes, interests, objections) in {$language}.
        PROMPT;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array{text: string, hub_run_id: ?string, model: ?string, cost_usd: ?float}  $run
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
    ): ConversationInsight {
        $clean = InsightAnswers::clean($answer, $transcript);

        $intent = $clean['intent'];
        $outcome = $clean['outcome'];
        $source = 'ai';
        $value = $clean['estimated_value_cents'];

        // The ledger outranks the model, both ways it can disagree.
        if ($recordedCents > 0) {
            $intent = Intent::Purchase;
            $outcome = Outcome::Won;
            $source = 'ledger';
            $value = $recordedCents;
        }

        if ($outcome === Outcome::None) {
            $value = null;
        } elseif ($value === null && in_array($outcome, [Outcome::Lost, Outcome::Open], true) && $setting->average_ticket_cents) {
            // No price was said: the business's typical sale is the honest
            // estimate, and the report calls every value an estimate.
            $value = (int) $setting->average_ticket_cents;
        }

        $resolvedAt = $conversation->resolved_at ?? now();

        return DB::transaction(function () use ($conversation, $tenant, $transcript, $clean, $run, $recordedCents, $currency, $intent, $outcome, $source, $value, $resolvedAt) {
            $insight = ConversationInsight::updateOrCreate(
                ['conversation_id' => $conversation->id],
                [
                    'tenant_id' => $tenant->id,
                    'connection_id' => $conversation->connection_id,
                    'contact_id' => $conversation->contact_id,
                    'status' => ConversationInsight::STATUS_DONE,
                    'analyzed_up_to_message_id' => $transcript->lastMessageId,
                    'intent' => $intent,
                    'outcome' => $outcome,
                    'outcome_source' => $source,
                    'lost_reason' => $outcome === Outcome::Lost ? ($clean['lost_reason'] ?? LostReason::Other) : null,
                    'lost_reason_detail' => $outcome === Outcome::Lost ? $clean['lost_reason_detail'] : null,
                    'estimated_value_cents' => $value,
                    'recorded_sales_cents' => $recordedCents > 0 ? $recordedCents : null,
                    'currency' => $currency,
                    'summary' => $clean['summary'],
                    'error' => null,
                    'hub_run_id' => $run['hub_run_id'],
                    'model' => $run['model'],
                    'cost_usd' => $run['cost_usd'],
                    'resolved_at' => $resolvedAt,
                    'analyzed_at' => now(),
                ],
            );

            // Rewritten whole: a reopened thread read again is one new reading,
            // not a second opinion added to the first.
            $insight->agents()->delete();

            foreach ($clean['agents'] as $agent) {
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

    /**
     * Fold this conversation's reading of the customer into their profile.
     *
     * The newest reading wins for how they like to be talked to (people do
     * change, and the latest conversation is the best evidence); interests and
     * objections accumulate, newest first, so the profile remembers what they
     * asked about last month too.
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

        if ($isNewConversation && $outcome !== Outcome::None) {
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
