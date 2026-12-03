<?php

namespace App\Services\Insights;

use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Conversation;
use App\Services\BusinessHours;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The times of one conversation, measured by code — never by the model, which
 * is bad at arithmetic and will invent a figure rather than admit it cannot
 * count. Every response-time number in a report comes from here.
 *
 * Stage 1 of "Analisar agora" (see InsightAuditService): computed for every
 * conversation of the period, summed up by {@see self::aggregate()}, and the
 * per-conversation figures also travel in the header of its review so the
 * analyst can read "replied after 42 minutes" instead of working it out.
 */
class ConversationMetrics
{
    /** A conversation whose last word is the customer's, this old, is unanswered. */
    public const UNANSWERED_MINUTES = 30;

    /**
     * @return array{
     *     conversation_id: int, first_customer_at: ?string, first_reply_at: ?string,
     *     first_reply_by: ?string, first_reply_seconds: ?int, started_outside_hours: ?bool,
     *     handoff_at: ?string, handoff_wait_seconds: ?int, handoff_unanswered: bool,
     *     last_from: ?string, unanswered: bool, unanswered_minutes: ?int
     * }
     */
    public static function for(Conversation $conversation, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $conversation->loadMissing('connection');

        $rows = DB::table('messages')
            ->where('conversation_id', $conversation->id)
            ->where('message_type', '!=', MessageType::Info->value)
            ->whereNull('unsend_at')
            ->orderBy('id')
            ->get(['id', 'sender_type', 'sent_by_user_id', 'sent_by_ai_hub_agent_id', 'created_at']);

        $firstCustomer = $rows->firstWhere('sender_type', SenderType::Incoming->value);
        $firstCustomerAt = $firstCustomer ? Carbon::parse($firstCustomer->created_at) : null;

        $firstReply = $firstCustomer
            ? $rows->first(fn ($row) => $row->id > $firstCustomer->id && $row->sender_type === SenderType::Outgoing->value)
            : null;
        $firstReplyAt = $firstReply ? Carbon::parse($firstReply->created_at) : null;

        $handoffAt = $conversation->handoff_at ? Carbon::parse($conversation->handoff_at) : null;
        $firstHumanAfter = $handoffAt
            ? $rows->first(fn ($row) => $row->sent_by_user_id && Carbon::parse($row->created_at)->greaterThanOrEqualTo($handoffAt))
            : null;

        $last = $rows->last();
        $lastFrom = $last === null ? null : ($last->sender_type === SenderType::Incoming->value ? 'customer' : 'team');
        $lastAt = $last ? Carbon::parse($last->created_at) : null;
        $silentMinutes = $lastAt ? (int) floor(abs($lastAt->diffInSeconds($now)) / 60) : null;

        return [
            'conversation_id' => $conversation->id,
            'first_customer_at' => $firstCustomerAt?->toIso8601String(),
            'first_reply_at' => $firstReplyAt?->toIso8601String(),
            'first_reply_by' => $firstReply === null ? null : self::author($firstReply),
            'first_reply_seconds' => $firstCustomerAt && $firstReplyAt ? (int) abs($firstCustomerAt->diffInSeconds($firstReplyAt)) : null,
            'started_outside_hours' => $firstCustomerAt && $conversation->connection
                ? ! BusinessHours::isOpen($conversation->connection, $firstCustomerAt)
                : null,
            'handoff_at' => $handoffAt?->toIso8601String(),
            'handoff_wait_seconds' => $handoffAt && $firstHumanAfter
                ? (int) abs($handoffAt->diffInSeconds(Carbon::parse($firstHumanAfter->created_at)))
                : null,
            'handoff_unanswered' => $handoffAt !== null && $firstHumanAfter === null,
            'last_from' => $lastFrom,
            'unanswered' => $lastFrom === 'customer' && $silentMinutes !== null && $silentMinutes >= self::UNANSWERED_MINUTES,
            'unanswered_minutes' => $lastFrom === 'customer' ? $silentMinutes : null,
        ];
    }

    private static function author(object $row): string
    {
        if ($row->sent_by_user_id) {
            return 'human';
        }

        return $row->sent_by_ai_hub_agent_id ? 'ai_agent' : 'automated';
    }

    /** The lines the analyst reads in a conversation's header. */
    public static function header(array $metrics): string
    {
        $minutes = fn (?int $seconds) => $seconds === null ? 'n/a' : round($seconds / 60, 1).' min';

        return implode("\n", array_filter([
            'First reply: '.$minutes($metrics['first_reply_seconds']).($metrics['first_reply_by'] ? ' (by '.$metrics['first_reply_by'].')' : ''),
            $metrics['started_outside_hours'] === null ? null : 'Started outside business hours: '.($metrics['started_outside_hours'] ? 'yes' : 'no'),
            $metrics['handoff_at'] === null ? 'Handoff to a human: none'
                : 'Handoff to a human: yes, '.($metrics['handoff_unanswered'] ? 'no human replied after it' : 'first human reply after '.$minutes($metrics['handoff_wait_seconds'])),
            $metrics['unanswered'] ? 'The customer\'s last message is still unanswered ('.$metrics['unanswered_minutes'].' min).' : null,
        ]));
    }

    /**
     * Stage 1 for a whole period.
     *
     * @param  list<array<string, mixed>>  $rows  one for() per conversation
     * @param  list<int>  $newLeadIds  conversations whose contact first wrote inside the period
     * @return array<string, mixed>
     */
    public static function aggregate(array $rows, array $newLeadIds, string $timezone, CarbonInterface $from, CarbonInterface $to): array
    {
        $replies = array_values(array_filter($rows, fn ($row) => $row['first_reply_seconds'] !== null));
        $pick = fn (callable $filter) => array_map(fn ($row) => $row['first_reply_seconds'], array_values(array_filter($replies, $filter)));

        $handoffs = array_values(array_filter($rows, fn ($row) => $row['handoff_at'] !== null));
        $waits = array_values(array_filter(array_map(fn ($row) => $row['handoff_wait_seconds'], $handoffs), fn ($v) => $v !== null));

        $started = array_values(array_filter($rows, fn ($row) => $row['first_customer_at'] !== null
            && Carbon::parse($row['first_customer_at'])->betweenIncluded($from, $to)));

        $byHour = array_fill(0, 24, 0);
        $byWeekday = array_fill(1, 7, 0);

        foreach ($started as $row) {
            $at = Carbon::parse($row['first_customer_at'])->setTimezone($timezone);
            $byHour[$at->hour]++;
            $byWeekday[$at->dayOfWeekIso]++;
        }

        $known = array_values(array_filter($started, fn ($row) => $row['started_outside_hours'] !== null));
        $outside = count(array_filter($known, fn ($row) => $row['started_outside_hours']));

        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['conversation_id']] = $row;
        }

        $leadsNotFollowed = array_values(array_filter($newLeadIds, fn ($id) => ($byId[$id]['last_from'] ?? null) === 'customer'));

        return [
            'conversations' => count($rows),
            'first_reply' => [
                'all' => self::spread($pick(fn () => true)),
                'ai_agent' => self::spread($pick(fn ($row) => $row['first_reply_by'] === 'ai_agent')),
                'human' => self::spread($pick(fn ($row) => $row['first_reply_by'] === 'human')),
                'inside_hours' => self::spread($pick(fn ($row) => $row['started_outside_hours'] === false)),
                'outside_hours' => self::spread($pick(fn ($row) => $row['started_outside_hours'] === true)),
            ],
            'handoffs' => [
                'count' => count($handoffs),
                'wait' => self::spread($waits),
                'waited_over_hour' => count(array_filter($waits, fn ($v) => $v > 3600)),
                'no_human_reply' => count(array_filter($handoffs, fn ($row) => $row['handoff_unanswered'])),
                'no_human_reply_ids' => array_values(array_map(fn ($row) => $row['conversation_id'], array_filter($handoffs, fn ($row) => $row['handoff_unanswered']))),
            ],
            'unanswered' => [
                'count' => count(array_filter($rows, fn ($row) => $row['unanswered'])),
                'ids' => array_values(array_map(fn ($row) => $row['conversation_id'], array_filter($rows, fn ($row) => $row['unanswered']))),
            ],
            'new_leads' => [
                'count' => count($newLeadIds),
                'not_followed_up' => count($leadsNotFollowed),
                'not_followed_up_ids' => $leadsNotFollowed,
            ],
            'outside_hours' => [
                'count' => $outside,
                'share' => count($known) > 0 ? round($outside / count($known) * 100, 1) : null,
            ],
            'volume' => ['by_hour' => $byHour, 'by_weekday' => array_values($byWeekday)],
        ];
    }

    /**
     * Median and 90th percentile, in seconds.
     *
     * @param  list<int>  $values
     * @return array{count: int, median: ?int, p90: ?int}
     */
    public static function spread(array $values): array
    {
        sort($values);
        $count = count($values);

        $at = function (float $percentile) use ($values, $count): ?int {
            if ($count === 0) {
                return null;
            }

            return (int) $values[max(0, (int) ceil($percentile / 100 * $count) - 1)];
        };

        return ['count' => $count, 'median' => $at(50), 'p90' => $at(90)];
    }
}
