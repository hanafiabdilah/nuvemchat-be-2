<?php

namespace App\Services\Insights;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Type;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Events\InsightAuditUpdated;
use App\Exceptions\Billing\CreditExhaustedException;
use App\Exceptions\Insights\InsightAuditRunningException;
use App\Exceptions\Insights\InsightReadingException;
use App\Exceptions\UserFacingException;
use App\Jobs\FinishInsightAudit;
use App\Jobs\RunInsightAuditReadings;
use App\Models\Conversation;
use App\Models\ConversationInsight;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Models\InsightSetting;
use App\Models\User;
use App\Services\AiTokens\KnownModelPrices;
use App\Services\Credits\CreditPricing;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * "Analisar agora": the customer picks a period, sees how many conversations
 * will be read and what it will cost, and gets one written report.
 *
 *  Stage 1 (code)  pick the conversations, measure the times (ConversationMetrics)
 *  Stage 2 (AI)    one reading per conversation, a few in flight at a time,
 *                  each checked by code; unchanged conversations reuse their
 *                  stored reading (ConversationAnalyzer::read)
 *  Stage 3 (code)  add it all up (InsightAuditTotals), then one AI call writes
 *                  the report from the totals and the quoted findings
 *                  (FinishInsightAudit)
 *
 * Nothing is spent before the person has seen the preview and pressed Start.
 */
class InsightAuditService
{
    public function __construct(
        private readonly InsightAnalyst $analyst,
        private readonly ConversationAnalyzer $analyzer,
    ) {}

    /**
     * The period and filters, validated. Dates arrive as the workspace's own
     * clock ("2026-11-30T14:00"); stored and queried in UTC.
     *
     * @param  array<string, mixed>  $input
     * @return array{from: CarbonInterface, to: CarbonInterface, timezone: string, connection_ids: list<int>, handled_by: string, only_new_leads: bool}
     */
    public function criteria(User $user, array $input): array
    {
        $validator = validator($input, [
            'from' => ['required', 'date_format:Y-m-d\TH:i'],
            'to' => ['required', 'date_format:Y-m-d\TH:i'],
            'connection_ids' => ['nullable', 'array'],
            'connection_ids.*' => ['integer'],
            'handled_by' => ['nullable', 'in:any,ai_agent,human,both'],
            'only_new_leads' => ['nullable', 'boolean'],
        ]);

        $data = $validator->validate();
        $timezone = $user->tenant->displayTimezone();
        $from = Carbon::createFromFormat('Y-m-d\TH:i', $data['from'], $timezone)->startOfMinute();
        $to = Carbon::createFromFormat('Y-m-d\TH:i', $data['to'], $timezone)->endOfMinute();
        $maxDays = (int) config('insights.max_days', 31);

        if ($from->greaterThanOrEqualTo($to)) {
            throw ValidationException::withMessages(['to' => __('insights.period_order')]);
        }

        if ($from->diffInDays($to) > $maxDays) {
            throw ValidationException::withMessages(['to' => __('insights.period_too_long', ['days' => $maxDays])]);
        }

        return [
            'from' => $from->utc(),
            'to' => $to->utc(),
            'timezone' => $timezone,
            'connection_ids' => array_values(array_map('intval', $data['connection_ids'] ?? [])),
            'handled_by' => $data['handled_by'] ?? 'any',
            'only_new_leads' => (bool) ($data['only_new_leads'] ?? false),
        ];
    }

    /**
     * Every conversation with at least one customer message in the period,
     * after the filters — closed, open, waiting, and new leads nobody answered
     * — that this person may read. Never groups or e-mail.
     */
    public function conversations(User $user, array $criteria): Builder
    {
        $from = $criteria['from'];
        $to = $criteria['to'];

        $query = Conversation::query()
            ->readableBy($user)
            ->where('conversations.type', Type::Private->value)
            ->whereHas('connection', fn ($q) => $q
                ->where('tenant_id', $user->tenant_id)
                ->where('channel', '!=', Channel::Email->value))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('messages')
                ->whereColumn('messages.conversation_id', 'conversations.id')
                ->where('messages.sender_type', SenderType::Incoming->value)
                ->where('messages.message_type', '!=', MessageType::Info->value)
                ->whereBetween('messages.created_at', [$from, $to]));

        if ($criteria['connection_ids'] !== []) {
            $query->whereIn('conversations.connection_id', $criteria['connection_ids']);
        }

        $wrote = fn (string $column) => fn ($q) => $q->select(DB::raw(1))
            ->from('messages')
            ->whereColumn('messages.conversation_id', 'conversations.id')
            ->whereNotNull("messages.{$column}");

        match ($criteria['handled_by']) {
            'ai_agent' => $query->whereExists($wrote('sent_by_ai_hub_agent_id')),
            'human' => $query->whereExists($wrote('sent_by_user_id')),
            'both' => $query->whereExists($wrote('sent_by_ai_hub_agent_id'))->whereExists($wrote('sent_by_user_id')),
            default => null,
        };

        if ($criteria['only_new_leads']) {
            $this->onlyNewLeads($query, $from);
        }

        return $query;
    }

    /** First contact inside the period: the customer never wrote before it, anywhere. */
    private function onlyNewLeads(Builder $query, CarbonInterface $from): Builder
    {
        return $query->whereNotExists(fn ($q) => $q->select(DB::raw(1))
            ->from('messages as earlier')
            ->join('conversations as earlier_c', 'earlier_c.id', '=', 'earlier.conversation_id')
            ->whereColumn('earlier_c.contact_id', 'conversations.contact_id')
            ->where('earlier.sender_type', SenderType::Incoming->value)
            ->where('earlier.created_at', '<', $from));
    }

    /**
     * What a run would read and cost, before anything is spent.
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, array $criteria): array
    {
        $tenant = $user->tenant;
        $setting = $this->analyst->settingFor($tenant);
        $ids = $this->conversations($user, $criteria)->orderBy('conversations.id')->pluck('conversations.id')->all();
        $found = count($ids);
        $cap = (int) config('insights.max_conversations', 300);
        $toRead = min($found, $cap);

        $reusable = 0;
        $estimate = null;

        if ($setting?->hasKey() && $found <= $cap && $found > 0) {
            $reusable = count($this->reusable($setting, $ids));
            $estimate = $this->estimate($setting, $ids, $toRead - $reusable);
        }

        return [
            'period' => [
                'from' => $criteria['from']->copy()->setTimezone($criteria['timezone'])->format('Y-m-d\TH:i'),
                'to' => $criteria['to']->copy()->setTimezone($criteria['timezone'])->format('Y-m-d\TH:i'),
                'timezone' => $criteria['timezone'],
            ],
            'found' => $found,
            'to_read' => $toRead,
            'over_cap' => $found > $cap,
            'cap' => $cap,
            'reusable' => $reusable,
            'estimate' => $estimate,
            'blockers' => $this->blockers($user, $setting),
            'running_audit_id' => InsightAudit::where('tenant_id', $tenant->id)
                ->whereIn('status', [InsightAudit::STATUS_RUNNING, InsightAudit::STATUS_SUMMARIZING])
                ->value('id'),
        ];
    }

    /**
     * Why a run cannot start, as codes the page words.
     *
     * @return list<string>
     */
    public function blockers(User $user, ?InsightSetting $setting): array
    {
        $blockers = [];

        if ($setting === null || ! $setting->hasKey() || $setting->providerCredential === null) {
            $blockers[] = 'key_missing';
        }

        // Without it the analyst cannot tell a lost sale from a question.
        if (blank(trim((string) $setting?->business_description))) {
            $blockers[] = 'business_missing';
        }

        return $blockers;
    }

    /**
     * Start a run. The guards from the brief: one run per workspace at a
     * time, the conversation cap, the business described, a key chosen.
     */
    public function start(User $user, array $criteria): InsightAudit
    {
        $tenant = $user->tenant;
        $setting = $this->analyst->settingFor($tenant);

        $blockers = $this->blockers($user, $setting);

        if (in_array('key_missing', $blockers, true)) {
            throw new UserFacingException(__('insights.key_missing'), 409, InsightAnalyst::SETUP_REQUIRED);
        }

        if (in_array('business_missing', $blockers, true)) {
            throw new UserFacingException(__('insights.business_missing'), 422, 'insights_business_missing');
        }

        // An empty balance behind a rented key stops the run before it starts.
        $setting = $this->analyst->assertReady($tenant);

        // So does an analyst the AI service would not set up: said here, on
        // the button, before a single conversation is paid for.
        try {
            $this->analyst->prepare($setting);
        } catch (InsightReadingException $e) {
            throw new UserFacingException(__('insights.analyst_setup_failed'), 502, 'insights_analyst_setup_failed');
        }

        return DB::transaction(function () use ($user, $tenant, $setting, $criteria) {
            // Locks the workspace's runs so two clicks cannot both start one.
            $running = InsightAudit::where('tenant_id', $tenant->id)
                ->whereIn('status', [InsightAudit::STATUS_RUNNING, InsightAudit::STATUS_SUMMARIZING])
                ->lockForUpdate()
                ->first();

            if ($running) {
                throw new InsightAuditRunningException(__('insights.audit_running'), $running->id);
            }

            $ids = $this->conversations($user, $criteria)->orderBy('conversations.id')->pluck('conversations.id')->all();
            $cap = (int) config('insights.max_conversations', 300);

            if ($ids === []) {
                throw ValidationException::withMessages(['from' => __('insights.nothing_to_read')]);
            }

            if (count($ids) > $cap) {
                throw ValidationException::withMessages(['from' => __('insights.too_many', ['count' => count($ids), 'cap' => $cap])]);
            }

            $reusable = $this->reusable($setting, $ids);

            $audit = InsightAudit::create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => InsightAudit::STATUS_RUNNING,
                'period_from' => $criteria['from'],
                'period_to' => $criteria['to'],
                'timezone' => $criteria['timezone'],
                'filters' => [
                    'connection_ids' => $criteria['connection_ids'],
                    'handled_by' => $criteria['handled_by'],
                    'only_new_leads' => $criteria['only_new_leads'],
                ],
                'to_read' => count($ids),
                'reused' => count($reusable),
                'started_at' => now(),
            ]);

            $now = now();

            foreach (array_chunk($ids, 200) as $chunk) {
                InsightAuditConversation::insert(array_map(fn ($id) => [
                    'insight_audit_id' => $audit->id,
                    'conversation_id' => $id,
                    'conversation_insight_id' => $reusable[$id] ?? null,
                    'status' => isset($reusable[$id]) ? InsightAuditConversation::REUSED : InsightAuditConversation::PENDING,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            // Stage 1 is all code and quick: measured now, so the report never
            // waits on it and the times describe the moment the run started.
            $audit->metrics = $this->measure($user, $criteria, $ids);
            $audit->save();

            DB::afterCommit(fn () => $this->kickOff($audit));

            return $audit;
        });
    }

    /**
     * Stored readings still valid for these conversations, keyed by
     * conversation id.
     *
     * @param  list<int>  $ids
     * @return array<int, int> conversation id => insight id
     */
    public function reusable(InsightSetting $setting, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rules = $this->analyst->rulesHash($setting);
        $last = DB::table('messages')
            ->whereIn('conversation_id', $ids)
            ->whereNull('unsend_at')
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(id) as last_id')
            ->pluck('last_id', 'conversation_id');

        $out = [];

        ConversationInsight::query()
            ->whereIn('conversation_id', $ids)
            ->where('status', ConversationInsight::STATUS_DONE)
            ->get(['id', 'conversation_id', 'cache_key'])
            ->each(function (ConversationInsight $insight) use ($last, $rules, &$out) {
                $key = hash('sha256', $insight->conversation_id.'|'.($last[$insight->conversation_id] ?? '').'|'.$rules);

                if ($insight->cache_key === $key) {
                    $out[$insight->conversation_id] = $insight->id;
                }
            });

        return $out;
    }

    /**
     * Time and cost, before anything is spent. An estimate: the preview says
     * so, and the report shows what it really cost.
     *
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function estimate(InsightSetting $setting, array $ids, int $toAnalyze): array
    {
        $prices = KnownModelPrices::for($setting->providerCredential?->provider, $setting->model);
        $parallel = max(1, (int) config('insights.parallel', 5));
        $seconds = (int) (ceil(max(0, $toAnalyze) / $parallel) * config('insights.estimate.seconds_per_conversation', 15)) + 30;

        if ($prices === null) {
            return ['seconds' => $seconds, 'cost_usd' => null, 'cost' => null, 'currency' => null, 'rented' => $setting->isRented()];
        }

        $reused = array_flip(array_keys($this->reusable($setting, $ids)));
        $toRead = array_values(array_filter($ids, fn ($id) => ! isset($reused[$id])));

        $chars = $toRead === [] ? 0 : (int) DB::table('messages')
            ->whereIn('conversation_id', $toRead)
            ->whereNull('unsend_at')
            ->selectRaw('SUM(COALESCE(LENGTH(body), 0)) + COUNT(*) * 40 as chars')
            ->value('chars');

        // What readings like these really cost in this workspace, once there
        // are enough of them: the instructions, the knowledge, the effort and
        // the model's thinking all weigh more than a token count can guess.
        $measured = $this->measuredCostPerReading($setting);

        $promptTokens = (int) ceil(mb_strlen($this->analyst->systemPrompt($setting)) / 3.5) + 2000;
        $transcriptTokens = (int) ceil($chars / 3.5) + $toAnalyze * 300;
        $outputTokens = $toAnalyze * (int) config('insights.estimate.output_tokens_per_conversation', 1500);
        $cachedShare = (float) config('insights.estimate.cached_input_price_share', 0.1);

        // First reading pays the instructions in full; the rest read them from cache.
        $inputUsd = ($transcriptTokens + $promptTokens + max(0, $toAnalyze - 1) * $promptTokens * $cachedShare) / 1_000_000 * $prices['input'];
        $outputUsd = $outputTokens / 1_000_000 * $prices['output'];
        $reportUsd = (config('insights.estimate.report_input_tokens', 15000) / 1_000_000 * $prices['input'])
            + (config('insights.estimate.report_output_tokens', 3000) / 1_000_000 * $prices['output']);
        $costUsd = round(($measured !== null ? $measured * count($toRead) : $inputUsd + $outputUsd) + $reportUsd, 4);

        $currency = $setting->tenant?->currency() ?? 'BRL';
        $cents = $setting->isRented()
            ? CreditPricing::priceRun($costUsd, $setting->providerCredential?->provider, $setting->model, $currency)['cents']
            : null;

        return [
            'seconds' => $seconds,
            'cost_usd' => $costUsd,
            // A rented key is paid from the balance, in the workspace's money
            // and with the platform's margin — that is the figure that matters.
            'cost' => $cents,
            'currency' => $cents !== null ? $currency : null,
            'rented' => $setting->isRented(),
        ];
    }

    /**
     * Average real cost of the workspace's recent readings with this model and
     * the current instructions — null until there are enough to mean
     * something. Includes the retries a reading needed, which is right: they
     * are part of what a reading costs.
     */
    private function measuredCostPerReading(InsightSetting $setting): ?float
    {
        $costs = ConversationInsight::query()
            ->where('tenant_id', $setting->tenant_id)
            ->where('status', ConversationInsight::STATUS_DONE)
            ->where('model', $setting->model)
            ->where('prompt_version', InsightAnalyst::PROMPT_VERSION)
            ->whereNotNull('cost_usd')
            ->orderByDesc('analyzed_at')
            ->limit(50)
            ->pluck('cost_usd');

        return $costs->count() >= 5 ? (float) $costs->avg() : null;
    }

    /**
     * Stage 1: the times of every conversation of the run, summed up.
     *
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function measure(User $user, array $criteria, array $ids): array
    {
        $rows = [];

        Conversation::query()->with('connection')->whereIn('id', $ids)->chunkById(100, function ($chunk) use (&$rows) {
            foreach ($chunk as $conversation) {
                $rows[] = ConversationMetrics::for($conversation);
            }
        });

        $newLeads = $this->onlyNewLeads(
            Conversation::query()->whereIn('conversations.id', $ids),
            $criteria['from'],
        )->pluck('conversations.id')->map(fn ($id) => (int) $id)->all();

        return ConversationMetrics::aggregate($rows, $newLeads, $criteria['timezone'], $criteria['from'], $criteria['to']);
    }

    /** Put the first readings in flight, or go straight to the report when everything was reused. */
    public function kickOff(InsightAudit $audit): void
    {
        $pending = InsightAuditConversation::where('insight_audit_id', $audit->id)
            ->where('status', InsightAuditConversation::PENDING)
            ->count();

        if ($pending === 0) {
            FinishInsightAudit::dispatch($audit->id)->onQueue(config('insights.queue'));

            return;
        }

        $lanes = min($pending, max(1, (int) config('insights.parallel', 5)));

        for ($i = 0; $i < $lanes; $i++) {
            RunInsightAuditReadings::dispatch($audit->id)->onQueue(config('insights.queue'));
        }

        $this->broadcast($audit);
    }

    /**
     * One lane: claim the next pending conversation, read it, record how it
     * went, and hand the lane on. A run therefore never has more than
     * `parallel` readings queued — the queue it shares with the AI agent's
     * replies to customers is never flooded.
     */
    public function readNext(int $auditId): void
    {
        $audit = InsightAudit::with('tenant')->find($auditId);

        if ($audit === null || $audit->status !== InsightAudit::STATUS_RUNNING) {
            return;
        }

        // The provider asked this workspace's key to wait: every lane waits,
        // not only the one that was told.
        $pausedUntil = (int) Cache::get(self::pauseKey($audit->tenant_id), 0);

        if ($pausedUntil > time() && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            RunInsightAuditReadings::dispatch($auditId)
                ->onQueue(config('insights.queue'))
                ->delay(now()->addSeconds($pausedUntil - time()));

            return;
        }

        $row = DB::transaction(function () use ($auditId) {
            $row = InsightAuditConversation::where('insight_audit_id', $auditId)
                ->where('status', InsightAuditConversation::PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            $row?->update(['status' => InsightAuditConversation::RUNNING]);

            return $row;
        });

        if ($row === null) {
            $this->finishIfSettled($audit);

            return;
        }

        $status = InsightAuditConversation::DONE;
        $error = null;
        $insightId = null;

        try {
            $setting = $this->analyst->assertReady($audit->tenant);
            $conversation = Conversation::find($row->conversation_id);
            $result = $conversation ? $this->analyzer->read($conversation, $setting) : ['insight' => null, 'reused' => false];
            $insightId = $result['insight']?->id;

            if ($result['insight'] === null) {
                $status = InsightAuditConversation::FAILED;
                $error = 'nothing_to_read';
            } elseif ($result['reused']) {
                $status = InsightAuditConversation::REUSED;
            }
        } catch (CreditExhaustedException) {
            // Every reading after this one would fail the same way.
            $this->failPending($audit, 'credit_exhausted');
            $status = InsightAuditConversation::FAILED;
            $error = 'credit_exhausted';
        } catch (InsightReadingException $e) {
            if ($e->kind === InsightReadingException::RETRY && $this->retryLater($audit, $row, $e)) {
                return;
            }

            if ($e->kind === InsightReadingException::STOP) {
                // Nothing else in this run can succeed: stop it with the reason
                // on screen rather than paying for readings that cannot work.
                $row->update(['status' => InsightAuditConversation::FAILED, 'error' => $e->reason]);
                InsightAudit::whereKey($auditId)->increment('failed');
                $this->stop($audit, $e->reason);

                return;
            }

            Log::warning('InsightAuditService: a conversation could not be read', [
                'audit_id' => $auditId,
                'conversation_id' => $row->conversation_id,
                'reason' => $e->reason,
                'error' => $e->getMessage(),
            ]);

            // A content failure is already recorded on the conversation by
            // read(), with the key that keeps it from being paid for again.
            $status = InsightAuditConversation::FAILED;
            $error = $e->reason;

            if ($e->kind === InsightReadingException::RETRY) {
                ConversationAnalyzer::markFailed($row->conversation_id, $e->reason);
            }
        } catch (\Throwable $e) {
            Log::warning('InsightAuditService: a conversation could not be read', [
                'audit_id' => $auditId,
                'conversation_id' => $row->conversation_id,
                'error' => $e->getMessage(),
            ]);

            $status = InsightAuditConversation::FAILED;
            $error = $e instanceof \RuntimeException && str_contains($e->getMessage(), 'structured answer') ? 'unreadable_answer' : 'ai_failed';
            ConversationAnalyzer::markFailed($row->conversation_id, $error);
        }

        $row->update(['status' => $status, 'error' => $error, 'conversation_insight_id' => $insightId]);

        $column = match ($status) {
            InsightAuditConversation::REUSED => 'reused',
            InsightAuditConversation::FAILED => 'failed',
            default => 'done',
        };

        InsightAudit::whereKey($auditId)->increment($column);
        $audit->refresh();
        $this->broadcast($audit);

        if ($audit->status !== InsightAudit::STATUS_RUNNING) {
            return;
        }

        // Hand the lane on, or close the run when this was the last one.
        if (InsightAuditConversation::where('insight_audit_id', $auditId)->where('status', InsightAuditConversation::PENDING)->exists()) {
            RunInsightAuditReadings::dispatch($auditId)->onQueue(config('insights.queue'));
        } else {
            $this->finishIfSettled($audit);
        }
    }

    /** Tries per reading when the provider says "not now". */
    private const RETRIES_PER_READING = 3;

    /**
     * Put the reading back in the queue for when the provider said to come
     * back — a bounded number of times. False when it has used them up.
     */
    private function retryLater(InsightAudit $audit, InsightAuditConversation $row, InsightReadingException $e): bool
    {
        $key = "insights:audit-retry:{$row->id}";
        $tries = (int) Cache::get($key, 0);

        // ⚠️ A sync queue has no "later": a delayed job runs at once, and the
        // pause would dispatch it again, forever. There it fails instead.
        if ($tries >= self::RETRIES_PER_READING || config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            Cache::forget($key);

            return false;
        }

        Cache::put($key, $tries + 1, now()->addHour());
        $row->update(['status' => InsightAuditConversation::PENDING]);

        $wait = $e->retryAfter ?? 30;
        Cache::put(self::pauseKey($audit->tenant_id), time() + $wait, now()->addSeconds($wait + 5));

        Log::info('InsightAuditService: the provider asked to wait, reading again later', [
            'audit_id' => $audit->id,
            'conversation_id' => $row->conversation_id,
            'reason' => $e->reason,
            'retry_after' => $e->retryAfter,
            'try' => $tries + 1,
        ]);

        RunInsightAuditReadings::dispatch($audit->id)
            ->onQueue(config('insights.queue'))
            ->delay(now()->addSeconds($wait));

        return true;
    }

    private static function pauseKey(int $tenantId): string
    {
        return "insights:paused-until:{$tenantId}";
    }

    /**
     * End a run that cannot go on: the rest of it is marked not read, and the
     * reason is what the page says. Whatever was read stays on the record.
     */
    public function stop(InsightAudit $audit, string $reason): void
    {
        $updated = InsightAudit::whereKey($audit->id)
            ->whereIn('status', [InsightAudit::STATUS_RUNNING, InsightAudit::STATUS_SUMMARIZING])
            ->update(['status' => InsightAudit::STATUS_FAILED, 'error' => $reason, 'finished_at' => now()]);

        if ($updated === 1) {
            $this->failPending($audit, $reason);
            $this->broadcast($audit->refresh());
        }
    }

    /** Every pending reading of the run fails with one reason. */
    public function failPending(InsightAudit $audit, string $reason): void
    {
        $count = InsightAuditConversation::where('insight_audit_id', $audit->id)
            ->where('status', InsightAuditConversation::PENDING)
            ->update(['status' => InsightAuditConversation::FAILED, 'error' => $reason]);

        if ($count > 0) {
            InsightAudit::whereKey($audit->id)->increment('failed', $count);
        }
    }

    /**
     * Move the run to the report exactly once: the last lane and the sweep can
     * both get here, and only the one whose update lands dispatches.
     */
    public function finishIfSettled(InsightAudit $audit): void
    {
        $open = InsightAuditConversation::where('insight_audit_id', $audit->id)
            ->whereIn('status', [InsightAuditConversation::PENDING, InsightAuditConversation::RUNNING])
            ->exists();

        if ($open) {
            return;
        }

        $claimed = InsightAudit::whereKey($audit->id)
            ->where('status', InsightAudit::STATUS_RUNNING)
            ->update(['status' => InsightAudit::STATUS_SUMMARIZING]);

        if ($claimed === 1) {
            FinishInsightAudit::dispatch($audit->id)->onQueue(config('insights.queue'));
            $this->broadcast($audit->refresh());
        }
    }

    public function cancel(InsightAudit $audit): void
    {
        $updated = InsightAudit::whereKey($audit->id)
            ->whereIn('status', [InsightAudit::STATUS_RUNNING, InsightAudit::STATUS_SUMMARIZING])
            ->update(['status' => InsightAudit::STATUS_CANCELLED, 'finished_at' => now()]);

        if ($updated === 1) {
            $this->failPending($audit, 'cancelled');
            $this->broadcast($audit->refresh());
        }
    }

    /**
     * Readings whose worker died (timeout, deploy) never report back. Called
     * by the hourly sweep: they are marked failed and the run carries on.
     */
    public function recoverStuck(): void
    {
        InsightAuditConversation::query()
            ->where('status', InsightAuditConversation::RUNNING)
            ->where('updated_at', '<', now()->subMinutes(10))
            ->get()
            ->each(function (InsightAuditConversation $row) {
                $row->update(['status' => InsightAuditConversation::FAILED, 'error' => 'timeout']);
                InsightAudit::whereKey($row->insight_audit_id)->increment('failed');
            });

        InsightAudit::query()
            ->where('status', InsightAudit::STATUS_RUNNING)
            ->where('updated_at', '<', now()->subMinutes(10))
            ->get()
            ->each(function (InsightAudit $audit) {
                if (InsightAuditConversation::where('insight_audit_id', $audit->id)->where('status', InsightAuditConversation::PENDING)->exists()) {
                    RunInsightAuditReadings::dispatch($audit->id)->onQueue(config('insights.queue'));
                } else {
                    $this->finishIfSettled($audit);
                }
            });

        // A report call that died leaves the run summarizing forever.
        InsightAudit::query()
            ->where('status', InsightAudit::STATUS_SUMMARIZING)
            ->where('updated_at', '<', now()->subMinutes(20))
            ->each(fn (InsightAudit $audit) => FinishInsightAudit::dispatch($audit->id)->onQueue(config('insights.queue')));
    }

    public function broadcast(InsightAudit $audit): void
    {
        try {
            broadcast(new InsightAuditUpdated($audit));
        } catch (\Throwable $e) {
            Log::warning('InsightAuditService: could not broadcast the run progress', [
                'audit_id' => $audit->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
