<?php

namespace App\Services\Contact;

use App\Models\Connection;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;

/**
 * The connections a contact belongs to (`contact_connections`): the fact
 * ContactAccess decides by.
 *
 * Written in two places that between them cover every way a contact reaches a
 * connection: Contact::createFromExternalData() (every channel handler, the
 * phone-book sync, campaigns, templates) and Conversation::save() (a contact
 * that already existed, writing to another connection).
 */
final class ContactConnections
{
    private const CHUNK = 1000;

    public static function link(Contact|int $contact, Connection|int|null $connection): void
    {
        $contactId = $contact instanceof Contact ? $contact->id : $contact;
        $connectionId = $connection instanceof Connection ? $connection->id : $connection;

        if (! $contactId || ! $connectionId) {
            return;
        }

        // Read first: this runs for every inbound message that looks its
        // contact up, and after the first one the answer is always "already".
        $linked = DB::table('contact_connections')
            ->where('contact_id', $contactId)
            ->where('connection_id', $connectionId)
            ->exists();

        if (! $linked) {
            // insertOrIgnore for the two webhooks that arrive at once.
            DB::table('contact_connections')->insertOrIgnore([
                'contact_id' => $contactId,
                'connection_id' => $connectionId,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Link every contact to the connections it already has conversations on,
     * and group members to the connection of their group. Safe to repeat.
     *
     * Read, then written in chunks — never `INSERT … SELECT`, which would hold
     * locks on `conversations` while webhooks wait to write to it.
     *
     * @return int rows added
     */
    public static function backfill(?int $tenantId = null, bool $dryRun = false): int
    {
        $direct = DB::table('conversations')
            ->join('contacts', 'contacts.id', '=', 'conversations.contact_id')
            ->join('connections', 'connections.id', '=', 'conversations.connection_id')
            ->select('contacts.id as contact_id', 'connections.id as connection_id');

        $members = DB::table('conversation_participants')
            ->join('conversations', 'conversations.id', '=', 'conversation_participants.conversation_id')
            ->join('contacts', 'contacts.id', '=', 'conversation_participants.contact_id')
            ->join('connections', 'connections.id', '=', 'conversations.connection_id')
            ->select('contacts.id as contact_id', 'connections.id as connection_id');

        $added = 0;

        foreach ([$direct, $members] as $pairs) {
            $pairs
                ->when($tenantId, fn ($q) => $q->where('contacts.tenant_id', $tenantId))
                ->leftJoin('contact_connections as linked', fn ($join) => $join
                    ->on('linked.contact_id', '=', 'contacts.id')
                    ->on('linked.connection_id', '=', 'connections.id'))
                ->whereNull('linked.contact_id')
                ->distinct()
                ->get()
                ->chunk(self::CHUNK)
                ->each(function ($chunk) use (&$added, $dryRun) {
                    $added += $dryRun ? $chunk->count() : self::insert($chunk->map(fn ($row) => [
                        'contact_id' => $row->contact_id,
                        'connection_id' => $row->connection_id,
                    ])->all());
                });
        }

        return $added;
    }

    /**
     * Give a connection the contacts that belong to none and were created in a
     * window — how a phone-book sync from before this table existed is put
     * back where it came from: its contacts share the minute it ran in.
     *
     * @return int contacts linked (or that would be)
     */
    public static function adopt(Connection $connection, \DateTimeInterface $from, \DateTimeInterface $to, bool $dryRun = false): int
    {
        $ids = DB::table('contacts')
            ->where('tenant_id', $connection->tenant_id)
            ->where('is_group', false)
            ->where('channel', $connection->channel->value)
            ->whereBetween('created_at', [$from, $to])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('contact_connections')
                ->whereColumn('contact_connections.contact_id', 'contacts.id'))
            ->pluck('id');

        if ($dryRun) {
            return $ids->count();
        }

        return $ids->chunk(self::CHUNK)->sum(fn ($chunk) => self::insert($chunk->map(fn ($id) => [
            'contact_id' => $id,
            'connection_id' => $connection->id,
        ])->all()));
    }

    /** @param  array<int, array{contact_id: int, connection_id: int}>  $rows */
    private static function insert(array $rows): int
    {
        $now = now();

        return DB::table('contact_connections')->insertOrIgnore(
            array_values(array_map(fn (array $row) => $row + ['created_at' => $now], $rows))
        );
    }
}
