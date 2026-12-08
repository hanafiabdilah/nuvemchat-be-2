<?php

namespace App\Jobs;

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Events\ConnectionUpdated;
use App\Models\Connection;
use App\Services\Contact\PhoneBookContacts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Second half of "Import phone contacts": save the rows someone confirmed on
 * the preview (PhoneContactsPreview), and nothing else. The live `Contact`
 * webhook covers what is saved or edited on the phone from now on.
 *
 * Every row goes through PhoneBookContacts::save(), the same rules as the
 * webhook: never a duplicate, manual > address book > push name. The rules
 * are checked again here, so a row that went stale since the preview (the
 * contact arrived by message in between, someone typed a name) is not
 * forced through — it counts as unchanged.
 *
 * The rows ride in the cache (APPLY_KEY), not in the job payload: they are
 * names from someone's phone, and a queue payload outlives the run in the
 * failed-jobs table.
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

    public static function applyKey(int $connectionId): string
    {
        return 'phone-contacts-apply:'.$connectionId;
    }

    public static function isRunning(Connection $connection): bool
    {
        return in_array($connection->fresh()?->credentials['contacts_import']['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * Queue the confirmed rows. False when this connection cannot run one, or
     * one is on its way.
     *
     * @param  list<array{action: string, phone: ?string, lid: ?string, name: ?string}>  $rows
     */
    public static function start(Connection $connection, array $rows, int $selected): bool
    {
        if ($connection->channel !== Channel::WhatsappApiway || $connection->status !== ConnectionStatus::Active) {
            return false;
        }

        $started = DB::transaction(function () use ($connection, $selected) {
            $locked = Connection::lockForUpdate()->find($connection->id);
            $credentials = $locked?->credentials ?? [];

            if (! $locked || in_array($credentials['contacts_import']['status'] ?? null, ['queued', 'running'], true)) {
                return false;
            }

            $credentials['contacts_import'] = [
                'status' => 'queued',
                'selected' => $selected,
                'queued_at' => now()->toIso8601String(),
            ];
            $locked->update(['credentials' => $credentials]);

            return true;
        });

        if (! $started) {
            return false;
        }

        Cache::put(self::applyKey($connection->id), $rows, now()->addHours(2));

        self::dispatch($connection->id);
        self::announce($connection->fresh());

        Log::info('ImportPhoneContacts: queued', ['connection_id' => $connection->id, 'selected' => $selected]);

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

        $rows = Cache::pull(self::applyKey($connection->id));

        try {
            if (! is_array($rows)) {
                throw new \RuntimeException('The confirmed rows were not found');
            }

            $tally = [
                PhoneBookContacts::CREATED => 0,
                PhoneBookContacts::UPDATED => 0,
                PhoneBookContacts::UNCHANGED => 0,
                PhoneBookContacts::IGNORED => 0,
            ];

            foreach ($rows as $row) {
                // A rename only ever renames: if the contact vanished since
                // the preview, it is not created behind anyone's back.
                $outcome = $phoneBook->save(
                    $connection,
                    $row['phone'] ?? null,
                    $row['lid'] ?? null,
                    $row['name'] ?? null,
                    createMissing: ($row['action'] ?? null) === 'create',
                );

                // "same" rows only become the address book's name; they were
                // never a visible change, so they are not counted.
                if (($row['action'] ?? null) !== 'same') {
                    $tally[$outcome]++;
                }
            }

            $this->setState($connection, [
                'status' => 'done',
                'created' => $tally[PhoneBookContacts::CREATED],
                'updated' => $tally[PhoneBookContacts::UPDATED],
                'unchanged' => $tally[PhoneBookContacts::UNCHANGED] + $tally[PhoneBookContacts::IGNORED],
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
        Cache::forget(self::applyKey($this->connectionId));

        $connection = Connection::find($this->connectionId);

        if ($connection && in_array($connection->credentials['contacts_import']['status'] ?? null, ['queued', 'running'], true)) {
            $this->setState($connection, ['status' => 'failed', 'finished_at' => now()->toIso8601String()]);
        }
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
