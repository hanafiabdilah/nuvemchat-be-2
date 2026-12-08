<?php

namespace App\Services\Contact;

use App\Models\Connection;
use App\Support\PhoneVariants;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The preview of an "Import phone contacts" run: what would be created, what
 * would be renamed (before → after), and what stays as it is — computed from
 * the phone's address book without writing anything. Nothing is saved until
 * someone confirms it (ImportPhoneContacts takes the confirmed rows).
 *
 * Lives in the cache, one per connection, for TTL_MINUTES: a preview of a
 * phone book is a snapshot, and confirming one from yesterday would apply
 * names the seller may have changed since. The rows are re-checked on apply
 * anyway (PhoneBookContacts::save).
 *
 * Holds names from someone's phone, so it never outlives that window and is
 * never logged.
 */
final class PhoneContactsPreview
{
    public const TTL_MINUTES = 120;

    /** A run that never finished is taken as dead after this. */
    private const RUNNING_STALE_MINUTES = 10;

    public function __construct(private readonly PhoneBookContacts $phoneBook) {}

    public static function key(int $connectionId): string
    {
        return 'phone-contacts-preview:'.$connectionId;
    }

    /** @return array<string, mixed>|null */
    public static function get(int $connectionId): ?array
    {
        $preview = Cache::get(self::key($connectionId));

        return is_array($preview) ? $preview : null;
    }

    /** Whether a preview is being built right now. */
    public static function isRunning(int $connectionId): bool
    {
        $preview = self::get($connectionId);

        return ($preview['status'] ?? null) === 'running'
            && now()->diffInMinutes($preview['started_at'] ?? now(), true) < self::RUNNING_STALE_MINUTES;
    }

    /** Claim the slot for a new preview. False when one is already being built. */
    public static function begin(int $connectionId): bool
    {
        if (self::isRunning($connectionId)) {
            return false;
        }

        Cache::put(self::key($connectionId), [
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
        ], now()->addMinutes(self::TTL_MINUTES));

        return true;
    }

    public static function fail(int $connectionId): void
    {
        Cache::put(self::key($connectionId), [
            'status' => 'failed',
            'finished_at' => now()->toIso8601String(),
        ], now()->addMinutes(self::TTL_MINUTES));
    }

    public static function forget(int $connectionId): void
    {
        Cache::forget(self::key($connectionId));
    }

    /**
     * Plan every entry and store the result as the ready preview.
     *
     * @param  list<array{phone: ?string, lid: ?string, name: ?string, person: bool}>  $entries
     * @return array<string, mixed>
     */
    public function build(Connection $connection, array $entries): array
    {
        $rows = [];
        $same = [];
        $counts = ['create' => 0, 'rename' => 0, 'same' => 0, 'locked' => 0, 'ignored' => 0];

        // The phone lists one person under both their number and their @lid,
        // and a Brazilian mobile can come in both spellings: one row each.
        $seenContacts = [];
        $seenNumbers = [];

        foreach ($entries as $entry) {
            $plan = $entry['person']
                ? $this->phoneBook->plan($connection, $entry['phone'], $entry['lid'], $entry['name'])
                : ['action' => 'ignored', 'reason' => 'not_person'];

            $action = $plan['action'];

            if ($action !== 'ignored') {
                if ($plan['contact_id'] !== null) {
                    if (isset($seenContacts[$plan['contact_id']])) {
                        continue;
                    }
                    $seenContacts[$plan['contact_id']] = true;
                } elseif ($plan['phone'] !== null) {
                    $variants = PhoneVariants::of($plan['phone']);
                    if (array_intersect($variants, array_keys($seenNumbers)) !== []) {
                        continue;
                    }
                    foreach ($variants as $variant) {
                        $seenNumbers[$variant] = true;
                    }
                }
            }

            $counts[$action]++;

            if ($action === 'create' || $action === 'rename') {
                $rows[] = [
                    'key' => (string) ($plan['phone'] ?? $plan['lid']),
                    'action' => $action,
                    'phone' => $plan['phone'],
                    'lid' => $plan['lid'],
                    'name' => $plan['name'],
                    'name_before' => $plan['name_before'],
                    'customer_before' => $plan['customer_before'],
                    'customer_after' => $plan['customer_after'],
                ];
            } elseif ($action === 'same') {
                // No visible change, but the name becomes the address book's,
                // so a later push name cannot take it away. Applied with the
                // confirmed rows, never shown as a choice.
                $same[] = ['phone' => $plan['phone'], 'lid' => $plan['lid'], 'name' => $plan['name']];
            }
        }

        // Alphabetical the way a person reads it: "Mãe" before "Maria".
        $sortKey = fn (array $row) => mb_strtolower(Str::ascii((string) $row['name']));
        usort($rows, fn (array $a, array $b) => strcmp($sortKey($a), $sortKey($b)));

        $preview = [
            'status' => 'ready',
            'token' => Str::random(32),
            'finished_at' => now()->toIso8601String(),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->toIso8601String(),
            'counts' => $counts,
            'rows' => $rows,
            'same' => $same,
        ];

        Cache::put(self::key($connection->id), $preview, now()->addMinutes(self::TTL_MINUTES));

        return $preview;
    }
}
