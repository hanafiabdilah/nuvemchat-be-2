<?php

namespace App\Services\Insights;

use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One conversation as text the analyst can read — whole, including what was
 * said before the period being audited, because a reply only makes sense
 * against the question it answers.
 *
 *     --- 2026-11-30 ---
 *     [m_8812] 14:02 (+0m) CUSTOMER: quanto custa o proxy ISP?
 *     [m_8813] 14:02 (+0m) AI_AGENT: O ISP custa R$ 32 por 30 dias...
 *     [event]  14:09 HANDOFF to human (reason: customer_asked)
 *     [m_8820] 14:51 (+42m) HUMAN (Taisa): Oi! Posso ajudar?
 *
 * Every message carries its id, so a finding can link to the exact message
 * and code can refuse a quote the model made up. Times are on the workspace's
 * clock; the gap since the previous line is what lets the model see a slow
 * reply rather than guess one. Events (handoffs, status changes, transfers)
 * sit in the same timeline as the words.
 *
 * Personal data is masked before any of it is written (PersonalDataMask), and
 * the masked text of each message is kept so a quote can be checked against
 * exactly what the model saw.
 */
class ConversationTranscript
{
    /** Messages loaded; a conversation longer than this keeps its newest. */
    public const MAX_MESSAGES = 3000;

    /** Characters kept per message — a pasted contract is not the conversation. */
    public const MAX_MESSAGE_CHARS = 2000;

    /**
     * Characters of transcript sent: config('insights.max_transcript_chars').
     * Past it, the opening and the most recent part are kept and the middle is
     * dropped — how it started and how it ended are what decide a sale.
     */
    public static function maxChars(): int
    {
        return max(5000, (int) config('insights.max_transcript_chars', 50000));
    }

    /**
     * @param  string  $text  the transcript
     * @param  array<int, array{name: string, messages: int}>  $agents  people who wrote, keyed by user id
     * @param  list<int>  $aiAgentIds  the workspace AI agents that answered in it
     * @param  array<int, string>  $messageTexts  masked text of every message, keyed by id
     * @param  array<int, array{user_id: ?int, ai_hub_agent_id: ?int}>  $authors  who wrote each message
     */
    public function __construct(
        public readonly string $text,
        public readonly array $agents,
        public readonly array $aiAgentIds,
        public readonly array $messageTexts,
        public readonly array $authors,
        public readonly ?int $lastMessageId,
        public readonly int $incoming,
        public readonly int $outgoing,
        public readonly bool $cut,
        public readonly int $omitted,
    ) {}

    public static function for(Conversation $conversation, string $timezone = 'UTC'): self
    {
        $loaded = $conversation->messages()
            ->whereNull('unsend_at')
            ->orderByDesc('id')
            ->limit(self::MAX_MESSAGES + 1)
            ->get();

        $olderDropped = $loaded->count() > self::MAX_MESSAGES;

        /** @var Collection<int, Message> $messages */
        $messages = $loaded->take(self::MAX_MESSAGES)->reverse()->values();

        $names = User::query()
            ->whereIn('id', $messages->pluck('sent_by_user_id')->filter()->unique())
            ->pluck('name', 'id');

        $mask = new PersonalDataMask;

        // Words and events on one clock. The handoff is the one event that is
        // not a message row: the platform records it on the conversation.
        $entries = $messages->map(fn (Message $message) => ['at' => $message->created_at, 'message' => $message])->all();

        if ($conversation->handoff_at) {
            $entries[] = ['at' => $conversation->handoff_at, 'handoff' => (string) ($conversation->handoff_reason ?? 'unknown')];
            usort($entries, fn ($a, $b) => $a['at'] <=> $b['at']);
        }

        $lines = [];
        $agents = [];
        $aiAgentIds = [];
        $messageTexts = [];
        $authors = [];
        $incoming = 0;
        $outgoing = 0;
        $previous = null;
        $day = null;

        foreach ($entries as $entry) {
            /** @var CarbonInterface $at */
            $at = Carbon::parse($entry['at'])->setTimezone($timezone);

            if ($at->toDateString() !== $day) {
                $day = $at->toDateString();
                $lines[] = "--- {$day} ---";
            }

            if (isset($entry['handoff'])) {
                $lines[] = '[event] '.$at->format('H:i').' HANDOFF to human (reason: '.$entry['handoff'].')';

                continue;
            }

            /** @var Message $message */
            $message = $entry['message'];

            if ($message->message_type === MessageType::Info) {
                $lines[] = '[event] '.$at->format('H:i').' '.self::clip($mask->mask(trim((string) $message->body)));

                continue;
            }

            $gap = $previous ? (int) floor(abs($previous->diffInSeconds($at)) / 60) : 0;
            $previous = $at;

            if ($message->sender_type === SenderType::Incoming) {
                $who = 'CUSTOMER';
                $incoming++;
            } elseif ($message->sent_by_user_id) {
                $id = (int) $message->sent_by_user_id;
                $name = (string) ($names[$id] ?? 'Attendant');
                $who = "HUMAN ({$name}, id {$id})";
                $agents[$id] = ['name' => $name, 'messages' => ($agents[$id]['messages'] ?? 0) + 1];
                $outgoing++;
            } elseif ($message->sent_by_ai_hub_agent_id) {
                $who = 'AI_AGENT';
                $aiAgentIds[(int) $message->sent_by_ai_hub_agent_id] = true;
                $outgoing++;
            } else {
                // A flow, a campaign, an accept message: written by no one.
                $who = 'AUTOMATED';
                $outgoing++;
            }

            $body = self::clip($mask->mask(self::body($message)));
            $messageTexts[$message->id] = $body;
            $authors[$message->id] = [
                'user_id' => $message->sent_by_user_id ? (int) $message->sent_by_user_id : null,
                'ai_hub_agent_id' => $message->sent_by_ai_hub_agent_id ? (int) $message->sent_by_ai_hub_agent_id : null,
            ];

            $lines[] = "[m_{$message->id}] ".$at->format('H:i')." (+{$gap}m) {$who}: {$body}";
        }

        [$text, $omitted] = self::fit($lines);

        if ($olderDropped) {
            $text = "[... older messages omitted ...]\n".$text;
        }

        return new self(
            text: $text,
            agents: $agents,
            aiAgentIds: array_keys($aiAgentIds),
            messageTexts: $messageTexts,
            authors: $authors,
            lastMessageId: $messages->last()?->id,
            incoming: $incoming,
            outgoing: $outgoing,
            cut: $olderDropped || $omitted > 0,
            omitted: $omitted,
        );
    }

    /** Words for what the message carried. */
    private static function body(Message $message): string
    {
        $text = trim((string) $message->body);
        $transcription = trim((string) ($message->meta['transcription']['text'] ?? ''));
        $type = $message->message_type;

        $text = match ($type) {
            MessageType::Audio => $transcription !== ''
                ? '[audio] transcript: "'.$transcription.'"'
                : '[audio, not transcribed]',
            MessageType::Image, MessageType::Video, MessageType::Document, MessageType::Sticker,
            MessageType::Location, MessageType::Contact => trim('['.$type->value.'] '.$text),
            MessageType::Unsupported => '[unsupported message]',
            default => $text !== '' ? $text : '['.($type?->value ?? 'message').']',
        };

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    private static function clip(string $text): string
    {
        return mb_strlen($text) > self::MAX_MESSAGE_CHARS
            ? mb_substr($text, 0, self::MAX_MESSAGE_CHARS).'…'
            : $text;
    }

    /**
     * @param  list<string>  $lines
     * @return array{0: string, 1: int} the text, and how many lines were dropped
     */
    private static function fit(array $lines): array
    {
        $text = implode("\n", $lines);

        $max = self::maxChars();
        $headChars = (int) floor($max / 8);

        if (mb_strlen($text) <= $max) {
            return [$text, 0];
        }

        $head = [];
        $used = 0;

        foreach ($lines as $line) {
            if ($used + mb_strlen($line) > $headChars) {
                break;
            }

            $head[] = $line;
            $used += mb_strlen($line) + 1;
        }

        $tail = [];
        $budget = $max - $used - 80;

        foreach (array_reverse(array_slice($lines, count($head))) as $line) {
            if ($budget - mb_strlen($line) < 0) {
                break;
            }

            array_unshift($tail, $line);
            $budget -= mb_strlen($line) + 1;
        }

        $omitted = count($lines) - count($head) - count($tail);

        return [implode("\n", $head)."\n[... {$omitted} messages omitted ...]\n".implode("\n", $tail), $omitted];
    }
}
