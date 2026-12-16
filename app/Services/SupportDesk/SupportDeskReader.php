<?php

namespace App\Services\SupportDesk;

use App\Enums\Conversation\Status;
use App\Enums\Conversation\Type;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AiAgentHub\AiAttachments;
use App\Services\Contact\ContactIdentity;
use App\Services\Webhook\Handlers\Chat\WhatsappApiwayHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The support queue as another system of the same workspace needs to see it:
 * who wrote, who answered last and since when somebody is owed a reply.
 *
 * Read-only by construction. It states times, never a verdict — whether a
 * thread "is late" depends on the workspace's own hours, which live in the
 * system that asks.
 *
 * Exclusive threads are never returned: their content belongs to the handler
 * and the owners, and an API key is neither.
 */
class SupportDeskReader
{
    /** Who wrote a line, as the caller sees it. */
    public const FROM_CUSTOMER = 'customer';

    public const FROM_HUMAN = 'human';

    public const FROM_AI = 'ai';

    public const FROM_FLOW = 'flow';

    /** Sent outside the platform (the phone itself, another integration). */
    public const FROM_EXTERNAL = 'external';

    protected const TEXT_CAP = 1500;

    /**
     * @param  array<int, string>  $connectionIds  public ids; empty = every connection
     * @param  array<int, int>  $ids  only these conversations; empty = all
     * @return Collection<int, array<string, mixed>>
     */
    public function queue(int $tenantId, array $connectionIds, int $hours, int $limit, array $ids = []): Collection
    {
        $conversations = $this->scope($tenantId, $connectionIds)
            ->where('last_message_at', '>=', now()->subHours($hours))
            ->when($ids !== [], fn (Builder $q) => $q->whereIn('id', $ids))
            // A closed thread only matters when it had been handed to a person:
            // the caller checks whether anybody answered before it was closed.
            ->where(fn (Builder $q) => $q->where('status', '!=', Status::Resolved)->orWhereNotNull('handoff_at'))
            ->with(['contact', 'connection'])
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $times = $this->times($conversations->pluck('id')->all());

        return $conversations->map(fn (Conversation $c) => $this->present($c, $times->get($c->id)))->values();
    }

    /** @return array<string, mixed>|null */
    public function conversation(int $tenantId, int $id, int $messages): ?array
    {
        $conversation = $this->scope($tenantId, [])->with(['contact', 'connection'])->find($id);

        if ($conversation === null) {
            return null;
        }

        $lines = $this->visible(Message::query())
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit($messages)
            ->get()
            ->reverse()
            ->map(fn (Message $m) => [
                'id' => $m->id,
                'from' => $this->from($m),
                'type' => $m->message_type?->value,
                'text' => $this->text($m),
                'at' => $this->iso($m->sent_at ?? $m->created_at),
            ])
            ->values()
            ->all();

        return $this->present($conversation, $this->times([$conversation->id])->get($conversation->id)) + ['messages' => $lines];
    }

    /**
     * What people wrote in one of the team's own WhatsApp groups, oldest first.
     * `quoted_id` is WhatsApp's id of the message they answered, which is the
     * id the sender of that message chose — how the caller knows what a reply
     * is about.
     *
     * Without `$after` it returns no lines, only where the group stands now, so
     * a caller starting up never replays old orders.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array{last_id: int}}
     */
    public function groupMessages(int $tenantId, string $jid, ?int $after, int $limit): array
    {
        $threads = Conversation::query()
            ->where('external_id', $jid)
            ->where('type', Type::Group)
            ->whereIn('connection_id', Connection::where('tenant_id', $tenantId)->select('id'))
            ->pluck('id');
        $scope = fn (): Builder => $this->visible(Message::query())
            ->whereIn('conversation_id', $threads)
            ->where('sender_type', SenderType::Incoming);

        if ($after === null) {
            return ['data' => [], 'meta' => ['last_id' => (int) $scope()->max('id')]];
        }

        $lines = $scope()->where('id', '>', $after)->with('contact')->orderBy('id')->limit($limit)->get();
        $handler = app(WhatsappApiwayHandler::class);

        return [
            'data' => $lines->map(fn (Message $m) => [
                'id' => $m->id,
                'at' => $this->iso($m->sent_at ?? $m->created_at),
                'type' => $m->message_type?->value,
                'text' => $this->text($m),
                'author_phone' => $m->contact !== null ? (ContactIdentity::for($m->contact)['phone'] ?? null) : null,
                'quoted_id' => $handler->quotedMessageExternalId((array) ($m->meta ?? [])),
            ] + $this->groupContext((array) data_get($m->meta, 'Message', [])))->all(),
            'meta' => ['last_id' => (int) ($lines->last()?->id ?? $after)],
        ];
    }

    /**
     * Who the line marks (the ids WhatsApp uses in the group) and what it quotes.
     *
     * @return array{mentions: list<string>, quoted_text: string|null}
     */
    protected function groupContext(array $message): array
    {
        $context = [];
        foreach ($message as $node) {
            if (is_array($node) && is_array($node['contextInfo'] ?? null)) {
                $context = $node['contextInfo'];
                break;
            }
        }
        $quoted = (array) ($context['quotedMessage'] ?? []);
        $text = $quoted['conversation'] ?? data_get($quoted, 'extendedTextMessage.text') ?? data_get($quoted, 'imageMessage.caption');

        return [
            'mentions' => array_values(array_filter((array) ($context['mentionedJID'] ?? $context['mentionedJid'] ?? []), 'is_string')),
            'quoted_text' => is_string($text) && trim($text) !== '' ? mb_substr($text, 0, 1500) : null,
        ];
    }

    /** @param  array<int, string>  $connectionIds */
    protected function scope(int $tenantId, array $connectionIds): Builder
    {
        $connections = Connection::where('tenant_id', $tenantId)
            ->when($connectionIds !== [], fn ($q) => $q->whereIn('public_id', $connectionIds))
            ->pluck('id');

        return Conversation::query()
            ->whereIn('connection_id', $connections)
            ->where('type', Type::Private)
            ->whereNull('exclusive_at');
    }

    protected function visible(Builder $query): Builder
    {
        return $query->whereNull('unsend_at')->where('message_type', '!=', MessageType::Info);
    }

    /**
     * Last time each side wrote, per conversation.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, object>
     */
    protected function times(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $at = 'COALESCE(sent_at, created_at)';
        $in = SenderType::Incoming->value;
        $out = SenderType::Outgoing->value;

        return $this->visible(Message::query())
            ->whereIn('conversation_id', $ids)
            ->groupBy('conversation_id')
            ->toBase()
            ->get([
                'conversation_id',
                DB::raw("MAX(CASE WHEN sender_type = '{$in}' THEN {$at} END) AS last_customer_at"),
                DB::raw("MAX(CASE WHEN sender_type = '{$in}' THEN id END) AS last_customer_message_id"),
                DB::raw("MAX(CASE WHEN sender_type = '{$out}' THEN {$at} END) AS last_reply_at"),
                DB::raw("MAX(CASE WHEN sender_type = '{$out}' AND sent_by_user_id IS NOT NULL THEN {$at} END) AS last_human_at"),
            ])
            ->keyBy('conversation_id');
    }

    /** @return array<string, mixed> */
    protected function present(Conversation $conversation, ?object $times): array
    {
        $contact = $conversation->contact;

        return [
            'id' => $conversation->id,
            'connection_id' => $conversation->connection->public_id,
            'channel' => $conversation->connection->channel->value,
            'status' => $conversation->status->value,
            'assigned' => $conversation->user_id !== null,
            'needs_human' => (bool) $conversation->needs_human,
            'handoff_at' => $this->iso($conversation->handoff_at),
            'handoff_reason' => $conversation->handoff_reason,
            'resolved_at' => $this->iso($conversation->resolved_at),
            'last_message_at' => $this->iso($conversation->last_message_at),
            'last_customer_at' => $this->iso($times?->last_customer_at),
            'last_customer_message_id' => $times?->last_customer_message_id !== null ? (int) $times->last_customer_message_id : null,
            'last_reply_at' => $this->iso($times?->last_reply_at),
            'last_human_at' => $this->iso($times?->last_human_at),
            'contact' => [
                'name' => $contact?->name,
                'phone' => $contact !== null ? (ContactIdentity::for($contact)['phone'] ?? null) : null,
            ],
        ];
    }

    protected function from(Message $message): string
    {
        return match (true) {
            $message->sender_type === SenderType::Incoming => self::FROM_CUSTOMER,
            $message->sent_by_user_id !== null => self::FROM_HUMAN,
            $message->sent_by_ai_hub_agent_id !== null => self::FROM_AI,
            $message->sent_by_flow_id !== null => self::FROM_FLOW,
            default => self::FROM_EXTERNAL,
        };
    }

    protected function text(Message $message): string
    {
        $body = trim((string) $message->body);

        if ($body === '') {
            // A voice note already written down reads as its words.
            $body = trim((string) data_get($message->meta, 'transcription.text'));
        }

        return $body !== '' ? mb_substr($body, 0, self::TEXT_CAP) : AiAttachments::describe($message);
    }

    protected function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601ZuluString();
    }
}
