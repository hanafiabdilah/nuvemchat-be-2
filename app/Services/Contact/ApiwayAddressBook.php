<?php

namespace App\Services\Contact;

use App\Models\Connection;
use App\Services\Connection\Proxy\ApiwayConfig;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The address book the phone behind an API Way connection holds, read from
 * the core's GET /v1/contacts/fetch-contacts.
 *
 * The core answers with whatsmeow's contact store, keyed by JID:
 *   { "<id>@s.whatsapp.net" | "<id>@lid": {FullName, FirstName, PushName,
 *     BusinessName, Found, RedactedPhone} }
 * It holds everyone the phone knows, not only the address book — people who
 * only ever wrote in come with a PushName and no FullName. Only FullName /
 * FirstName are a name the seller gave, so PushName is never read.
 */
final class ApiwayAddressBook
{
    /**
     * One row per entry: the number (digits) or the `@lid`, and the name the
     * seller gave, if any. `person` false = a group, newsletter or list.
     *
     * @return list<array{phone: ?string, lid: ?string, name: ?string, person: bool}>
     */
    public static function entries(Connection $connection): array
    {
        $rows = [];

        foreach (self::fetch($connection) as $jid => $info) {
            $jid = (string) $jid;
            $info = is_array($info) ? $info : [];

            $name = trim((string) ($info['FullName'] ?? $info['fullName'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($info['FirstName'] ?? $info['firstName'] ?? ''));
            }

            $user = explode(':', explode('@', $jid)[0])[0];

            $rows[] = match (true) {
                str_ends_with($jid, '@s.whatsapp.net') => ['phone' => $user, 'lid' => null, 'name' => $name, 'person' => true],
                str_ends_with($jid, '@lid') => ['phone' => null, 'lid' => $user.'@lid', 'name' => $name, 'person' => true],
                default => ['phone' => null, 'lid' => null, 'name' => $name, 'person' => false],
            };
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function fetch(Connection $connection): array
    {
        $credentials = $connection->credentials ?? [];

        if (empty($credentials['instance_id']) || empty($credentials['token'])) {
            throw new RuntimeException('Connection has no instance_id/token credentials');
        }

        $response = Http::withToken($credentials['token'])
            ->acceptJson()
            ->connectTimeout(15)
            ->timeout(90)
            ->get(rtrim(ApiwayConfig::baseUrl(), '/').'/v1/contacts/fetch-contacts', [
                'instanceId' => $credentials['instance_id'],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('fetch-contacts answered HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        $data = $response->json('data');

        if (! is_array($data)) {
            throw new RuntimeException('fetch-contacts answered with no contact list');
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
}
