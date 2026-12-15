<?php

namespace App\Services\Customers;

use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Notification\NotificationConfig;
use App\Support\PhoneVariants;
use App\Support\PlatformUrl;
use Illuminate\Support\Collection;

/**
 * The prospect's thread in the team's own Pingly inbox.
 *
 * Platform notifications go out through one connection of one workspace — ours
 * — so the thread they open, and the answer, are rows in this same database.
 * This reads whether there is one and whether the person answered, never what
 * they wrote: the conversation is read in the inbox, by whoever has access to
 * it there.
 *
 * Empty when notifications leave through another provider, or through a Pingly
 * that is not this one.
 */
class ProspectInbox
{
    /** The connection platform notifications go out through, if it is here. */
    public function connection(): ?Connection
    {
        if (NotificationConfig::provider() !== 'pingly') {
            return null;
        }

        $publicId = NotificationConfig::pinglyConnectionId();

        return $publicId ? Connection::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * @param  iterable<string|null>  $numbers  WhatsApp numbers, bare digits
     * @return array<string, array{url: string, replied_at: ?string}> keyed by the number asked about
     */
    public function threadsFor(iterable $numbers): array
    {
        $numbers = collect($numbers)->filter()->unique()->values();
        $connection = $numbers->isEmpty() ? null : $this->connection();

        if ($connection === null) {
            return [];
        }

        $contacts = Contact::query()
            ->where('tenant_id', $connection->tenant_id)
            ->whereIn('external_id', $numbers->flatMap(fn (string $number) => PhoneVariants::of($number))->unique())
            ->get(['id', 'external_id']);

        // The newest thread wins: keyBy keeps the last one.
        $conversations = Conversation::query()
            ->where('connection_id', $connection->id)
            ->whereIn('contact_id', $contacts->pluck('id'))
            ->orderBy('id')
            ->get(['id', 'contact_id'])
            ->keyBy('contact_id');

        $replies = $this->lastReplies($conversations->pluck('id'));
        $byPhone = $contacts->keyBy('external_id');
        $root = PlatformUrl::root() ?? rtrim((string) config('app.url'), '/');

        $threads = [];

        foreach ($numbers as $number) {
            // Either spelling of a Brazilian mobile, whichever has the newer thread.
            $conversation = collect(PhoneVariants::of($number))
                ->map(fn (string $phone) => $conversations->get($byPhone->get($phone)?->id))
                ->filter()
                ->sortByDesc('id')
                ->first();

            if ($conversation) {
                $threads[$number] = [
                    'url' => "{$root}/conversations?conversation={$conversation->id}",
                    'replied_at' => $replies->get($conversation->id),
                ];
            }
        }

        return $threads;
    }

    /** @return Collection<int, string> conversation id → when they last wrote */
    private function lastReplies(Collection $conversationIds): Collection
    {
        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('sender_type', SenderType::Incoming->value)
            ->where('message_type', '!=', MessageType::Info->value)
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(created_at) as replied_at')
            ->toBase()
            ->pluck('replied_at', 'conversation_id');
    }
}
