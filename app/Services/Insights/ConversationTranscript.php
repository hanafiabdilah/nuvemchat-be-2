<?php

namespace App\Services\Insights;

use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * One conversation as text the analyst can read.
 *
 * Every line carries the message id (so evidence can point back at a real
 * message, and a quote the model invents can be refused), the minutes since
 * the conversation started (so "answered too slowly" is something the model
 * can see rather than guess), and who wrote it — the customer, a named
 * attendant, the AI bot or an automated flow. Attribution is per message: one
 * thread can pass through the bot, a flow and two people before it closes.
 */
class ConversationTranscript
{
    /** Most messages read; the newest win. */
    public const MAX_MESSAGES = 300;

    /** Characters kept per message — a pasted contract is not the conversation. */
    public const MAX_MESSAGE_CHARS = 800;

    /**
     * Characters of transcript sent. Past this, the opening and the end are
     * kept and the middle is dropped: how it started and how it ended are
     * what decide a sale.
     */
    public const MAX_CHARS = 24000;

    private const HEAD_CHARS = 4000;

    /**
     * @param  string  $text  the transcript, one line per message
     * @param  array<int, array{name: string, messages: int}>  $agents  attendants who wrote, keyed by user id
     * @param  list<int>  $messageIds  ids that may be cited as evidence
     */
    public function __construct(
        public readonly string $text,
        public readonly array $agents,
        public readonly array $messageIds,
        public readonly ?int $lastMessageId,
        public readonly int $incoming,
        public readonly int $outgoing,
    ) {}

    public static function for(Conversation $conversation): self
    {
        /** @var Collection<int, Message> $messages */
        $messages = $conversation->messages()
            ->where('message_type', '!=', MessageType::Info->value)
            ->whereNull('unsend_at')
            ->orderByDesc('id')
            ->limit(self::MAX_MESSAGES)
            ->get()
            ->reverse()
            ->values();

        $userIds = $messages->pluck('sent_by_user_id')->filter()->unique()->values();
        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id');

        $start = $messages->first()?->created_at;
        $lines = [];
        $agents = [];
        $incoming = 0;
        $outgoing = 0;

        foreach ($messages as $message) {
            $minutes = $start ? (int) floor($start->diffInSeconds($message->created_at) / 60) : 0;

            if ($message->sender_type === SenderType::Incoming) {
                $who = 'Customer';
                $incoming++;
            } elseif ($message->sent_by_user_id) {
                $id = (int) $message->sent_by_user_id;
                $name = (string) ($names[$id] ?? 'Attendant');
                $who = "Attendant {$name} (id {$id})";
                $agents[$id] = ['name' => $name, 'messages' => ($agents[$id]['messages'] ?? 0) + 1];
                $outgoing++;
            } elseif ($message->sent_by_ai_hub_agent_id) {
                $who = 'AI bot';
                $outgoing++;
            } else {
                // A flow, a campaign, an accept message: written by no one.
                $who = 'Automated message';
                $outgoing++;
            }

            $lines[] = "#{$message->id} [+{$minutes}m] {$who}: ".self::body($message);
        }

        return new self(
            text: self::fit($lines),
            agents: $agents,
            messageIds: $messages->pluck('id')->map(fn ($id) => (int) $id)->all(),
            lastMessageId: $messages->last()?->id,
            incoming: $incoming,
            outgoing: $outgoing,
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
                ? '[voice note] '.$transcription
                : '[voice note, not transcribed]',
            MessageType::Image, MessageType::Video, MessageType::Document, MessageType::Sticker,
            MessageType::Location, MessageType::Contact => trim('['.$type->value.'] '.$text),
            MessageType::Unsupported => '[unsupported message]',
            default => $text !== '' ? $text : '['.($type?->value ?? 'message').']',
        };

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return mb_strlen($text) > self::MAX_MESSAGE_CHARS
            ? mb_substr($text, 0, self::MAX_MESSAGE_CHARS).'…'
            : $text;
    }

    /** @param  list<string>  $lines */
    private static function fit(array $lines): string
    {
        $text = implode("\n", $lines);

        if (mb_strlen($text) <= self::MAX_CHARS) {
            return $text;
        }

        $head = [];
        $used = 0;

        foreach ($lines as $line) {
            if ($used + mb_strlen($line) > self::HEAD_CHARS) {
                break;
            }

            $head[] = $line;
            $used += mb_strlen($line) + 1;
        }

        $tail = [];
        $budget = self::MAX_CHARS - $used - 60;

        foreach (array_reverse(array_slice($lines, count($head))) as $line) {
            if ($budget - mb_strlen($line) < 0) {
                break;
            }

            array_unshift($tail, $line);
            $budget -= mb_strlen($line) + 1;
        }

        return implode("\n", $head)."\n[… earlier messages omitted …]\n".implode("\n", $tail);
    }
}
