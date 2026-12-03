<?php

namespace App\Services\Insights;

use App\Enums\Insights\Outcome;
use App\Enums\Insights\ServiceArea;
use App\Models\Contact;
use App\Models\ContactInsight;
use App\Models\Conversation;
use App\Models\ConversationInsight;
use App\Models\ConversationInsightAgent;
use App\Models\User;
use App\Services\Statistics\StatsScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The AI reports, as numbers.
 *
 * Everything here is SQL over what the analyst stored and what the database
 * already knew — the AI reads conversations, it never counts them. Sales that
 * actually came in are read off the sales ledger; only the sales that did not
 * happen are the analyst's estimate, and the page calls them that.
 *
 * Every query is narrowed to the conversations this person may read
 * (Conversation::readableBy): a report quotes customers and judges attendants,
 * so it must not become a side door into an exclusive thread or an inbox the
 * person has no access to.
 */
class InsightReports
{
    public function __construct(
        private readonly StatsScope $scope,
        private readonly User $user,
    ) {}

    /** Insights in the period, for conversations this person may read, narrowed by the filters. */
    public function insights(): Builder
    {
        $query = ConversationInsight::query()
            ->where('conversation_insights.tenant_id', $this->scope->tenantId)
            ->where('conversation_insights.status', ConversationInsight::STATUS_DONE)
            ->whereBetween('conversation_insights.resolved_at', [$this->scope->from, $this->scope->to])
            ->whereIn('conversation_insights.conversation_id', $this->readableConversations());

        // The Statistics page's filters, with the Statistics page's meaning:
        // channel, connection, tag, and agent as "conversations this agent
        // owns". One filter bar must not mean two things on two pages.
        if ($this->scope->channels || $this->scope->connectionIds || $this->scope->tagIds || $this->scope->agentIds) {
            $query->whereIn('conversation_insights.conversation_id', $this->scope->conversations()->select('conversations.id'));
        }

        return $query;
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $currency = $this->currency();

        $totals = (clone $this->insights())
            ->selectRaw(implode(', ', [
                'COUNT(*) as analyzed',
                "SUM(CASE WHEN outcome IN ('won', 'lost', 'open') THEN 1 ELSE 0 END) as opportunities",
                "SUM(CASE WHEN outcome = 'won' THEN 1 ELSE 0 END) as won",
                "SUM(CASE WHEN outcome = 'lost' THEN 1 ELSE 0 END) as lost",
                "SUM(CASE WHEN outcome = 'open' THEN 1 ELSE 0 END) as open",
                "SUM(CASE WHEN outcome = 'lost' THEN COALESCE(estimated_value_cents, 0) ELSE 0 END) as lost_value",
                "SUM(CASE WHEN outcome = 'open' THEN COALESCE(estimated_value_cents, 0) ELSE 0 END) as open_value",
                "SUM(CASE WHEN outcome = 'won' AND outcome_source = 'ai' THEN COALESCE(estimated_value_cents, 0) ELSE 0 END) as won_unrecorded_value",
            ]))
            ->first();

        $opportunities = (int) ($totals->opportunities ?? 0);
        $won = (int) ($totals->won ?? 0);

        $lostReasons = (clone $this->insights())
            ->where('outcome', Outcome::Lost->value)
            ->groupBy('lost_reason')
            ->selectRaw('lost_reason, COUNT(*) as count, SUM(COALESCE(estimated_value_cents, 0)) as value')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'reason' => $row->lost_reason?->value ?? (string) $row->getRawOriginal('lost_reason'),
                'count' => (int) $row->count,
                'value_cents' => (int) $row->value,
            ])
            ->values()
            ->all();

        return [
            'currency' => $currency,
            'totals' => [
                'analyzed' => (int) ($totals->analyzed ?? 0),
                'opportunities' => $opportunities,
                'won' => $won,
                'lost' => (int) ($totals->lost ?? 0),
                'open' => (int) ($totals->open ?? 0),
                'conversion_rate' => $opportunities > 0 ? round($won / $opportunities * 100, 1) : null,
                'lost_value_cents' => (int) ($totals->lost_value ?? 0),
                'open_value_cents' => (int) ($totals->open_value ?? 0),
                // Money that came in is the ledger's, not the analyst's.
                'recorded_sales_cents' => $this->recordedSales($currency),
                'won_unrecorded_value_cents' => (int) ($totals->won_unrecorded_value ?? 0),
            ],
            'coverage' => $this->coverage(),
            'lost_reasons' => $lostReasons,
            'agents' => $this->agents(),
        ];
    }

    /**
     * How many of the period's resolved conversations were read, failed, or
     * are still waiting — so a thin report is understood as thin coverage,
     * not as a quiet month.
     *
     * @return array{analyzed: int, failed: int}
     */
    private function coverage(): array
    {
        $rows = ConversationInsight::query()
            ->where('tenant_id', $this->scope->tenantId)
            ->whereBetween('resolved_at', [$this->scope->from, $this->scope->to])
            ->whereIn('conversation_id', $this->readableConversations())
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as count')
            ->pluck('count', 'status');

        return [
            'analyzed' => (int) ($rows[ConversationInsight::STATUS_DONE] ?? 0),
            'failed' => (int) ($rows[ConversationInsight::STATUS_FAILED] ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function agents(): array
    {
        $rows = ConversationInsightAgent::query()
            ->join('conversation_insights', 'conversation_insights.id', '=', 'conversation_insight_agents.conversation_insight_id')
            ->whereIn('conversation_insights.id', (clone $this->insights())->select('conversation_insights.id'))
            ->when($this->scope->agentIds, fn ($q) => $q->whereIn('conversation_insight_agents.user_id', $this->scope->agentIds))
            ->groupBy('conversation_insight_agents.user_id')
            ->selectRaw(implode(', ', [
                'conversation_insight_agents.user_id',
                'COUNT(*) as conversations',
                'AVG(conversation_insight_agents.score) as avg_score',
                "SUM(CASE WHEN conversation_insights.outcome IN ('won', 'lost', 'open') THEN 1 ELSE 0 END) as opportunities",
                "SUM(CASE WHEN conversation_insights.outcome = 'won' THEN 1 ELSE 0 END) as won",
                "SUM(CASE WHEN conversation_insights.outcome = 'lost' THEN 1 ELSE 0 END) as lost",
                "SUM(CASE WHEN conversation_insights.outcome = 'lost' THEN COALESCE(conversation_insights.estimated_value_cents, 0) ELSE 0 END) as lost_value",
            ]))
            ->orderByDesc('conversations')
            ->get();

        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get(['id', 'name', 'avatar_path'])->keyBy('id');
        $areas = $this->areaCounts($rows->pluck('user_id')->all());

        return $rows->map(function ($row) use ($users, $areas) {
            $user = $users[$row->user_id] ?? null;
            $opportunities = (int) $row->opportunities;

            return [
                'user_id' => (int) $row->user_id,
                'name' => $user?->name,
                'avatar' => $user?->avatar_url,
                'conversations' => (int) $row->conversations,
                'avg_score' => $row->avg_score !== null ? round((float) $row->avg_score, 1) : null,
                'opportunities' => $opportunities,
                'won' => (int) $row->won,
                'lost' => (int) $row->lost,
                'conversion_rate' => $opportunities > 0 ? round((int) $row->won / $opportunities * 100, 1) : null,
                'lost_value_cents' => (int) $row->lost_value,
                'strengths' => $areas[$row->user_id]['strengths'] ?? [],
                'improvements' => $areas[$row->user_id]['improvements'] ?? [],
            ];
        })->values()->all();
    }

    /**
     * How often each area came up per attendant — counted in PHP over the
     * JSON lists, which both database drivers spell differently.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{strengths: list<array{area: string, count: int}>, improvements: list<array{area: string, count: int}>}>
     */
    private function areaCounts(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $counts = [];

        ConversationInsightAgent::query()
            ->whereIn('conversation_insight_id', (clone $this->insights())->select('conversation_insights.id'))
            ->whereIn('user_id', $userIds)
            ->select(['id', 'user_id', 'strengths', 'improvements'])
            ->chunkById(500, function ($rows) use (&$counts) {
                foreach ($rows as $row) {
                    foreach ($row->strengths ?? [] as $area) {
                        $counts[$row->user_id]['strengths'][$area] = ($counts[$row->user_id]['strengths'][$area] ?? 0) + 1;
                    }

                    foreach ($row->improvements ?? [] as $item) {
                        $area = $item['area'] ?? null;

                        if ($area !== null) {
                            $counts[$row->user_id]['improvements'][$area] = ($counts[$row->user_id]['improvements'][$area] ?? 0) + 1;
                        }
                    }
                }
            });

        $shape = function (array $byArea): array {
            arsort($byArea);

            return array_map(
                fn ($area, $count) => ['area' => $area, 'count' => $count],
                array_keys(array_slice($byArea, 0, 3, true)),
                array_slice($byArea, 0, 3, true),
            );
        };

        return array_map(fn (array $user) => [
            'strengths' => $shape($user['strengths'] ?? []),
            'improvements' => $shape($user['improvements'] ?? []),
        ], $counts);
    }

    /**
     * One attendant: their numbers, and the tips the analyst wrote for them,
     * newest first, each pointing at the conversation it is about.
     *
     * @return array<string, mixed>
     */
    public function agent(int $userId): array
    {
        $summary = collect($this->agents())->firstWhere('user_id', $userId);

        $rows = ConversationInsightAgent::query()
            ->with(['insight:id,conversation_id,contact_id,conversation_type,outcome,summary,resolved_at', 'insight.contact:id,name'])
            ->whereIn('conversation_insight_id', (clone $this->insights())->select('conversation_insights.id'))
            ->where('user_id', $userId)
            ->orderByDesc('resolved_at')
            ->limit(40)
            ->get();

        return [
            'summary' => $summary,
            'reviews' => $rows->map(fn (ConversationInsightAgent $row) => [
                'conversation_id' => $row->conversation_id,
                'contact' => $row->insight?->contact?->name,
                'resolved_at' => $row->resolved_at?->toIso8601String(),
                'score' => $row->score,
                'outcome' => $row->insight?->outcome?->value,
                'summary' => $row->insight?->summary,
                'strengths' => $row->strengths ?? [],
                'improvements' => $row->improvements ?? [],
                'evidence' => $row->evidence ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * The opportunities themselves — lost by default — biggest first.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function opportunities(string $outcome, int $page, int $perPage = 20): array
    {
        $query = (clone $this->insights())
            ->where('outcome', $outcome);

        $total = (clone $query)->count();

        $rows = $query
            ->with(['contact:id,name', 'agents.user:id,name'])
            ->orderByRaw('COALESCE(estimated_value_cents, 0) DESC')
            ->orderByDesc('resolved_at')
            ->forPage(max(1, $page), $perPage)
            ->get();

        return [
            'data' => $rows->map(fn (ConversationInsight $row) => [
                'conversation_id' => $row->conversation_id,
                'contact' => $row->contact?->name,
                'agents' => $row->agents->map(fn ($agent) => $agent->user?->name)->filter()->values()->all(),
                'outcome' => $row->outcome?->value,
                'value_cents' => $row->estimated_value_cents,
                'recorded' => $row->outcome_source === 'ledger',
                'lost_reason' => $row->lost_reason?->value,
                'lost_reason_detail' => $row->lost_reason_detail,
                'summary' => $row->summary,
                'suggested_follow_up' => $row->suggested_follow_up,
                'resolved_at' => $row->resolved_at?->toIso8601String(),
            ])->values()->all(),
            'total' => $total,
        ];
    }

    /**
     * Payments the platform confirmed in the period — the same ledger the
     * Sales tab reads.
     */
    private function recordedSales(string $currency): int
    {
        $query = DB::table('sales')
            ->where('tenant_id', $this->scope->tenantId)
            ->where('currency', $currency)
            ->whereBetween('sold_at', [$this->scope->from, $this->scope->to]);

        if (! $this->user->canAccessAllConnections()) {
            $query->whereIn('connection_id', $this->user->accessibleConnectionIds());
        }

        if ($this->scope->channels || $this->scope->connectionIds || $this->scope->tagIds || $this->scope->agentIds) {
            $query->whereIn('conversation_id', $this->scope->conversations()->select('conversations.id'));
        }

        return (int) $query->sum('amount_cents');
    }

    private function readableConversations(): Builder
    {
        return Conversation::query()->readableBy($this->user)->select('conversations.id');
    }

    private function currency(): string
    {
        return $this->user->tenant?->currency() ?? 'BRL';
    }

    /**
     * A customer's profile, for whoever may read the reports: what the analyst
     * gathered across their conversations, plus the signals the database
     * answers on its own — how they write, when, and where.
     *
     * @return array<string, mixed>
     */
    public static function contactProfile(Contact $contact, User $user): array
    {
        $profile = ContactInsight::where('contact_id', $contact->id)->first();

        $readable = Conversation::query()
            ->readableBy($user)
            ->where('conversations.contact_id', $contact->id)
            ->select('conversations.id');

        $incoming = DB::table('messages')
            ->whereIn('conversation_id', $readable)
            ->where('sender_type', 'incoming')
            ->where('message_type', '!=', 'info');

        $total = (clone $incoming)->count();
        $voice = (clone $incoming)->where('message_type', 'audio')->count();

        $hours = (clone $incoming)
            ->orderByDesc('id')
            ->limit(300)
            ->pluck('created_at')
            ->map(fn ($at) => \Illuminate\Support\Carbon::parse($at)->setTimezone($user->tenant?->displayTimezone() ?? 'UTC')->hour)
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take(3)
            ->values()
            ->all();

        $recent = ConversationInsight::query()
            ->where('contact_id', $contact->id)
            ->where('status', ConversationInsight::STATUS_DONE)
            ->whereIn('conversation_id', $readable)
            ->orderByDesc('resolved_at')
            ->limit(5)
            ->get(['conversation_id', 'conversation_type', 'outcome', 'summary', 'resolved_at']);

        return [
            'contact_id' => $contact->id,
            'analyzed' => (int) ($profile?->conversations_analyzed ?? 0),
            'profile' => $profile?->profile,
            'updated_at' => $profile?->updated_at?->toIso8601String(),
            'signals' => [
                'messages' => $total,
                'voice_share' => $total > 0 ? round($voice / $total * 100) : null,
                'active_hours' => $hours,
            ],
            'recent' => $recent->map(fn (ConversationInsight $row) => [
                'conversation_id' => $row->conversation_id,
                'conversation_type' => $row->conversation_type?->value,
                'outcome' => $row->outcome?->value,
                'summary' => $row->summary,
                'resolved_at' => $row->resolved_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return list<string> */
    public static function areas(): array
    {
        return ServiceArea::values();
    }
}
