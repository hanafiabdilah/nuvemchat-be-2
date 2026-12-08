<?php

namespace App\Jobs;

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Events\ConnectionUpdated;
use App\Models\Connection;
use App\Services\Connection\Proxy\ApiwayConfig;
use App\Services\Contact\PhoneBookContacts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Import phone contacts" for API Way: the address book the phone already
 * has, saved as contacts with the names the seller gave them. The live
 * `Contact` webhook only covers what is saved or edited from now on.
 *
 * The core's GET /v1/contacts/fetch-contacts answers with whatsmeow's contact
 * store, keyed by JID:
 *   { "<id>@s.whatsapp.net" | "<id>@lid": {FullName, FirstName, PushName,
 *     BusinessName, Found, RedactedPhone} }
 * It holds everyone the phone knows, not only the address book — people who
 * only ever wrote in come with a PushName and no FullName. Only FullName /
 * FirstName are a name the seller gave, so the rest is skipped.
 *
 * Every entry goes through PhoneBookContacts, the same rules as the webhook:
 * never a duplicate, manual > address book > push name. Running it twice
 * changes nothing the second time.
 *
 * `create_missing` false only renames contacts that already exist — a
 * seller's phone holds family and friends who are not customers.
 *
 * State lives in credentials.contacts_import (status queued → running →
 * done | failed, plus the tallies), which reaches the dashboard with the
 * connection.
 */
class ImportPhoneContacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 290;

    public int $tries = 1;

    public function __construct(public int $connectionId) {}

    /** Queue a run. False when this connection cannot run one, or one is on its way. */
    public static function start(Connection $connection, bool $createMissing): bool
    {
        if ($connection->channel !== Channel::WhatsappApiway || $connection->status !== ConnectionStatus::Active) {
            return false;
        }

        $started = DB::transaction(function () use ($connection, $createMissing) {
            $locked = Connection::lockForUpdate()->find($connection->id);
            $credentials = $locked?->credentials ?? [];

            if (! $locked || in_array($credentials['contacts_import']['status'] ?? null, ['queued', 'running'], true)) {
                return false;
            }

            $credentials['contacts_import'] = [
                'status' => 'queued',
                'create_missing' => $createMissing,
                'queued_at' => now()->toIso8601String(),
            ];
            $locked->update(['credentials' => $credentials]);

            return true;
        });

        if (! $started) {
            return false;
        }

        self::dispatch($connection->id);
        self::announce($connection->fresh());

        Log::info('ImportPhoneContacts: queued', ['connection_id' => $connection->id, 'create_missing' => $createMissing]);

        return true;
    }

    public function handle(PhoneBookContacts $phoneBook): void
    {
        $connection = DB::transaction(function () {
            $connection = Connection::lockForUpdate()->find($this->connectionId);

            if (! $connection || ($connection->credentials['contacts_import']['status'] ?? null) !== 'queued') {
                return null;
            }

            $this->setState($connection, ['status' => 'running', 'started_at' => now()->toIso8601String()]);

            return $connection;
        });

        if (! $connection) {
            return;
        }

        $createMissing = (bool) ($connection->credentials['contacts_import']['create_missing'] ?? true);

        try {
            $entries = $this->fetchContacts($connection);
            $tally = [
                PhoneBookContacts::CREATED => 0,
                PhoneBookContacts::UPDATED => 0,
                PhoneBookContacts::UNCHANGED => 0,
                PhoneBookContacts::IGNORED => 0,
            ];

            foreach ($entries as $jid => $info) {
                $tally[$this->importEntry($phoneBook, $connection, (string) $jid, is_array($info) ? $info : [], $createMissing)]++;
            }

            $this->setState($connection, [
                'status' => 'done',
                'created' => $tally[PhoneBookContacts::CREATED],
                'updated' => $tally[PhoneBookContacts::UPDATED],
                'unchanged' => $tally[PhoneBookContacts::UNCHANGED],
                'ignored' => $tally[PhoneBookContacts::IGNORED],
                'finished_at' => now()->toIso8601String(),
            ]);

            Log::info('ImportPhoneContacts: finished', ['connection_id' => $connection->id] + $tally);
        } catch (Throwable $th) {
            Log::error('ImportPhoneContacts: failed', [
                'connection_id' => $connection->id,
                'error' => $th->getMessage(),
            ]);

            $this->setState($connection, [
                'status' => 'failed',
                'finished_at' => now()->toIso8601String(),
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $connection = Connection::find($this->connectionId);

        if ($connection && in_array($connection->credentials['contacts_import']['status'] ?? null, ['queued', 'running'], true)) {
            $this->setState($connection, ['status' => 'failed', 'finished_at' => now()->toIso8601String()]);
        }
    }

    /** @param  array<string, mixed>  $info */
    private function importEntry(PhoneBookContacts $phoneBook, Connection $connection, string $jid, array $info, bool $createMissing): string
    {
        // FullName / FirstName are the address book; PushName is what the
        // person calls themselves and never counts as a name the seller gave.
        $name = trim((string) ($info['FullName'] ?? $info['fullName'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($info['FirstName'] ?? $info['firstName'] ?? ''));
        }

        $user = explode(':', explode('@', $jid)[0])[0];

        if (str_ends_with($jid, '@s.whatsapp.net')) {
            return $phoneBook->save($connection, $user, null, $name, $createMissing);
        }

        if (str_ends_with($jid, '@lid')) {
            return $phoneBook->save($connection, null, $user.'@lid', $name, $createMissing);
        }

        // Groups, newsletters, broadcast lists: not people.
        return PhoneBookContacts::IGNORED;
    }

    /** @return array<string, mixed> */
    protected function fetchContacts(Connection $connection): array
    {
        $credentials = $connection->credentials ?? [];

        if (empty($credentials['instance_id']) || empty($credentials['token'])) {
            throw new \RuntimeException('Connection has no instance_id/token credentials');
        }

        $response = Http::withToken($credentials['token'])
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(90)
            ->get(rtrim(ApiwayConfig::baseUrl(), '/').'/v1/contacts/fetch-contacts', [
                'instanceId' => $credentials['instance_id'],
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('fetch-contacts answered HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        $data = $response->json('data');

        if (! is_array($data)) {
            throw new \RuntimeException('fetch-contacts answered with no contact list');
        }

        // A list instead of the JID-keyed map: take the JID from each row.
        if (array_is_list($data)) {
            $keyed = [];
            foreach ($data as $row) {
                $jid = is_array($row) ? ($row['JID'] ?? $row['jid'] ?? $row['id'] ?? null) : null;
                if (is_string($jid)) {
                    $keyed[$jid] = $row;
                }
            }

            return $keyed;
        }

        return $data;
    }

    private function setState(Connection $connection, array $fields): void
    {
        $connection->refresh();
        $credentials = $connection->credentials ?? [];
        $credentials['contacts_import'] = array_merge($credentials['contacts_import'] ?? [], $fields);
        $connection->update(['credentials' => $credentials]);

        self::announce($connection);
    }

    private static function announce(?Connection $connection): void
    {
        if (! $connection) {
            return;
        }

        try {
            broadcast(new ConnectionUpdated($connection));
        } catch (Throwable $th) {
            Log::warning('ImportPhoneContacts: could not announce the state', [
                'connection_id' => $connection->id,
                'error' => $th->getMessage(),
            ]);
        }
    }
}
