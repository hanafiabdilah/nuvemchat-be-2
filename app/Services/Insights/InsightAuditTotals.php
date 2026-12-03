<?php

namespace App\Services\Insights;

use App\Enums\Insights\IssueCause;
use App\Enums\Insights\Outcome;
use App\Enums\Insights\Severity;
use App\Models\AiHubAgent;
use App\Models\ConversationInsight;
use App\Models\ConversationInsightIssue;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Models\User;

/**
 * Stage 3, the code half: everything a report says in numbers, added up from
 * the stored readings. The AI that writes the report afterwards receives these
 * figures and is told never to compute others — counting is this class's job.
 */
class InsightAuditTotals
{
    /** Examples kept per category, strongest first. */
    private const EXAMPLES = 3;

    /** @return array<string, mixed> */
    public static function compute(InsightAudit $audit): array
    {
        $rows = InsightAuditConversation::where('insight_audit_id', $audit->id)->get();
        $insightIds = $rows->pluck('conversation_insight_id')->filter()->all();

        $insights = ConversationInsight::query()
            ->with(['contact:id,name', 'issues'])
            ->whereIn('id', $insightIds)
            ->where('status', ConversationInsight::STATUS_DONE)
            ->get();

        $currency = $audit->tenant?->currency() ?? 'BRL';
        $issues = $insights->flatMap(fn (ConversationInsight $insight) => $insight->issues);
        $people = User::whereIn('id', $issues->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $bots = AiHubAgent::whereIn('id', $issues->pluck('ai_hub_agent_id')->filter()->unique())->pluck('name', 'id');

        $outcomes = ['won' => 0, 'lost' => 0, 'open' => 0, 'not_a_sale' => 0];
        $values = ['won_recorded_cents' => 0, 'won_estimated_cents' => 0, 'lost_cents' => 0, 'open_cents' => 0];
        $reasons = [];
        $types = [];
        $sentiment = ['positive' => 0, 'neutral' => 0, 'negative' => 0];

        foreach ($insights as $insight) {
            $outcome = $insight->outcome?->value ?? 'not_a_sale';
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            $types[$insight->conversation_type?->value ?? 'other'] = ($types[$insight->conversation_type?->value ?? 'other'] ?? 0) + 1;

            if ($insight->sentiment_at_end) {
                $sentiment[$insight->sentiment_at_end->value]++;
            }

            $value = (int) ($insight->estimated_value_cents ?? 0);

            match ($insight->outcome) {
                Outcome::Won => $insight->outcome_source === 'ledger'
                    ? $values['won_recorded_cents'] += $value
                    : $values['won_estimated_cents'] += $value,
                Outcome::Lost => $values['lost_cents'] += $value,
                Outcome::Open => $values['open_cents'] += $value,
                default => null,
            };

            if ($insight->outcome === Outcome::Lost) {
                $reason = $insight->lost_reason?->value ?? 'unknown';
                $reasons[$reason]['count'] = ($reasons[$reason]['count'] ?? 0) + 1;
                $reasons[$reason]['value_cents'] = ($reasons[$reason]['value_cents'] ?? 0) + $value;
                $reasons[$reason]['conversation_ids'][] = $insight->conversation_id;
            }
        }

        uasort($reasons, fn ($a, $b) => $b['count'] <=> $a['count']);

        $who = fn (ConversationInsightIssue $issue) => match ($issue->caused_by) {
            IssueCause::Human => $people[$issue->user_id] ?? null,
            IssueCause::AiAgent => $bots[$issue->ai_hub_agent_id] ?? null,
            default => null,
        };

        $example = fn (ConversationInsightIssue $issue) => [
            'conversation_id' => $issue->conversation_id,
            'message_id' => $issue->message_ids[0] ?? null,
            'quote' => $issue->quote,
            'what_should_have_happened' => $issue->what_should_have_happened,
            'caused_by' => $issue->caused_by->value,
            'severity' => $issue->severity->value,
            'who' => $who($issue),
        ];

        $rank = fn ($issue) => [self::severityRank($issue->severity), -$issue->id];

        // Problems ranked by how many conversations they hit.
        $categories = $issues->groupBy(fn ($issue) => $issue->category->value)
            ->map(fn ($group, $category) => [
                'category' => $category,
                'conversations' => $group->pluck('conversation_id')->unique()->count(),
                'issues' => $group->count(),
                'by_cause' => $group->countBy(fn ($issue) => $issue->caused_by->value)->all(),
                'by_severity' => $group->countBy(fn ($issue) => $issue->severity->value)->all(),
                'examples' => $group->sortBy($rank)->take(self::EXAMPLES)->map($example)->values()->all(),
            ])
            ->sortByDesc('conversations')
            ->values()
            ->all();

        $byCause = fn (IssueCause $cause) => $issues->filter(fn ($issue) => $issue->caused_by === $cause);

        $aiAgent = $byCause(IssueCause::AiAgent)->groupBy(fn ($issue) => $issue->category->value)
            ->map(fn ($group, $category) => [
                'category' => $category,
                'conversations' => $group->pluck('conversation_id')->unique()->count(),
                'high' => $group->where('severity', Severity::High)->count(),
                'examples' => $group->sortBy($rank)->take(self::EXAMPLES)->map($example)->values()->all(),
            ])
            ->sortByDesc('conversations')->values()->all();

        $human = $byCause(IssueCause::Human)->groupBy(fn ($issue) => (int) $issue->user_id)
            ->map(fn ($group, $userId) => [
                'user_id' => $userId ?: null,
                'name' => $userId ? ($people[$userId] ?? null) : null,
                'conversations' => $group->pluck('conversation_id')->unique()->count(),
                'categories' => $group->countBy(fn ($issue) => $issue->category->value)->sortDesc()->all(),
                'examples' => $group->sortBy($rank)->take(self::EXAMPLES)->map($example)->values()->all(),
            ])
            ->sortByDesc('conversations')->values()->all();

        $operations = $byCause(IssueCause::Operations)
            ->sortBy($rank)->take(10)->map($example)->values()->all();

        $recover = $insights
            ->filter(fn (ConversationInsight $insight) => $insight->outcome === Outcome::Open && filled($insight->suggested_follow_up))
            ->sortByDesc('estimated_value_cents')
            ->take(20)
            ->map(fn (ConversationInsight $insight) => [
                'conversation_id' => $insight->conversation_id,
                'contact' => $insight->contact?->name,
                'value_cents' => $insight->estimated_value_cents,
                'value_source' => $insight->value_source?->value,
                'follow_up' => $insight->suggested_follow_up,
                'summary' => $insight->summary,
            ])
            ->values()
            ->all();

        $lost = $insights
            ->filter(fn (ConversationInsight $insight) => $insight->outcome === Outcome::Lost)
            ->sortByDesc('estimated_value_cents')
            ->take(10)
            ->map(fn (ConversationInsight $insight) => [
                'conversation_id' => $insight->conversation_id,
                'contact' => $insight->contact?->name,
                'reason' => $insight->lost_reason?->value,
                'value_cents' => $insight->estimated_value_cents,
                'value_source' => $insight->value_source?->value,
                'summary' => $insight->summary,
                'message_id' => $insight->issues->sortBy($rank)->first()?->message_ids[0] ?? null,
            ])
            ->values()
            ->all();

        return [
            'currency' => $currency,
            'read' => $insights->count(),
            'reused' => $rows->where('status', InsightAuditConversation::REUSED)->count(),
            'not_read' => $rows->where('status', InsightAuditConversation::FAILED)
                ->map(fn ($row) => ['conversation_id' => $row->conversation_id, 'reason' => $row->error])
                ->values()->all(),
            'cut' => $insights->where('transcript_cut', true)->pluck('conversation_id')->values()->all(),
            'low_confidence' => $insights->filter(fn ($insight) => $insight->confidence?->value === 'low')->count(),
            'issues_without_proof' => (int) $insights->sum('issues_dropped'),
            'types' => $types,
            'outcomes' => $outcomes,
            'values' => $values,
            'lost_reasons' => collect($reasons)->map(fn ($row, $reason) => [
                'reason' => $reason,
                'count' => $row['count'],
                'value_cents' => $row['value_cents'],
                'conversation_ids' => array_slice($row['conversation_ids'], 0, 5),
            ])->values()->all(),
            'lost_examples' => $lost,
            'recover_now' => $recover,
            'sentiment_at_end' => $sentiment,
            'asked_for_human' => $insights->where('customer_asked_for_human', true)->count(),
            'categories' => $categories,
            'ai_agent' => $aiAgent,
            'human' => $human,
            'operations' => $operations,
        ];
    }

    private static function severityRank(?Severity $severity): int
    {
        return match ($severity) {
            Severity::High => 0,
            Severity::Medium => 1,
            default => 2,
        };
    }
}
