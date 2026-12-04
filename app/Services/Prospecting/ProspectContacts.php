<?php

namespace App\Services\Prospecting;

use App\Enums\Prospecting\WhatsappStatus;

/**
 * The contact lists on a prospect, and the WhatsApp verdict drawn from them.
 *
 * Shapes (all JSON columns on `prospects`):
 *   phones    [{number, kind, sources[]}]
 *   whatsapps [{number, status: confirmed|probable, sources[], evidence|null}]
 *   emails    [{address, sources[]}]
 *   websites  [{url, domain|null, sources[]}]
 *   socials   [{network, url, handle|null, sources[]}]
 *
 * Every entry says where it came from — "cnpj" (the register, often the
 * accountant's number), "overture" (the business's own listing) or "website"
 * — because that is how the person calling judges it.
 */
final class ProspectContacts
{
    /** @param  list<array<string, mixed>>  $list */
    public static function addPhone(array &$list, string $number, string $source): void
    {
        foreach ($list as &$entry) {
            if ($entry['number'] === $number) {
                $entry['sources'] = self::with($entry['sources'], $source);

                return;
            }
        }

        $list[] = ['number' => $number, 'kind' => ProspectPhone::kind($number), 'sources' => [$source]];
    }

    /**
     * A number the business itself calls WhatsApp. A confirmation upgrades a
     * probable entry; it never loses its first evidence.
     *
     * @param  list<array<string, mixed>>  $list
     */
    public static function addWhatsapp(array &$list, string $number, string $source, ?string $evidence = null): void
    {
        foreach ($list as &$entry) {
            if ($entry['number'] === $number) {
                $entry['status'] = WhatsappStatus::Confirmed->value;
                $entry['sources'] = self::with($entry['sources'], $source);
                $entry['evidence'] ??= $evidence;

                return;
            }
        }

        $list[] = ['number' => $number, 'status' => WhatsappStatus::Confirmed->value, 'sources' => [$source], 'evidence' => $evidence];
    }

    /** @param  list<array<string, mixed>>  $list */
    public static function addEmail(array &$list, string $address, string $source): void
    {
        $address = strtolower(trim($address));

        foreach ($list as &$entry) {
            if ($entry['address'] === $address) {
                $entry['sources'] = self::with($entry['sources'], $source);

                return;
            }
        }

        $list[] = ['address' => $address, 'sources' => [$source]];
    }

    /** @param  list<array<string, mixed>>  $list */
    public static function addWebsite(array &$list, string $url, string $source): void
    {
        $url = WebLinks::withScheme($url);
        $host = WebLinks::host($url);

        foreach ($list as &$entry) {
            if (WebLinks::host($entry['url']) === $host) {
                $entry['sources'] = self::with($entry['sources'], $source);

                return;
            }
        }

        $list[] = ['url' => $url, 'domain' => WebLinks::businessDomain($url), 'sources' => [$source]];
    }

    /** @param  list<array<string, mixed>>  $list */
    public static function addSocial(array &$list, string $url, string $source): void
    {
        $url = WebLinks::canonicalProfile($url);
        $key = strtolower($url);

        foreach ($list as &$entry) {
            if (strtolower($entry['url']) === $key) {
                $entry['sources'] = self::with($entry['sources'], $source);

                return;
            }
        }

        $list[] = ['network' => WebLinks::network($url), 'url' => $url, 'handle' => WebLinks::handle($url), 'sources' => [$source]];
    }

    /**
     * The WhatsApp list with every mobile number added as probable, and the
     * prospect's verdict and scope.
     *
     * Scope answers "one WhatsApp for every unit, or one per unit?", and is
     * only said when there are several units and their numbers are known.
     *
     * @param  array<string, mixed>  $prospect  phones, whatsapps, branches
     * @return array{whatsapps: list<array<string, mixed>>, whatsapp_status: string, whatsapp_scope: string|null}
     */
    public static function verdict(array $prospect): array
    {
        $whatsapps = array_values(array_filter((array) ($prospect['whatsapps'] ?? []), fn ($w) => ($w['status'] ?? null) === WhatsappStatus::Confirmed->value));
        $confirmed = array_column($whatsapps, 'number');

        foreach ((array) ($prospect['phones'] ?? []) as $phone) {
            if (($phone['kind'] ?? null) === ProspectPhone::MOBILE && ! in_array($phone['number'], $confirmed, true)) {
                $whatsapps[] = [
                    'number' => $phone['number'],
                    'status' => WhatsappStatus::Probable->value,
                    'sources' => $phone['sources'],
                    'evidence' => null,
                ];
            }
        }

        // Confirmed first, then the business's own listing before the register.
        usort($whatsapps, function (array $a, array $b) {
            $rank = fn (array $w) => ($w['status'] === WhatsappStatus::Confirmed->value ? 0 : 10)
                + (in_array('website', $w['sources'], true) ? 0 : (in_array('overture', $w['sources'], true) ? 1 : 2));

            return $rank($a) <=> $rank($b);
        });

        $status = match (true) {
            $confirmed !== [] => WhatsappStatus::Confirmed,
            $whatsapps !== [] => WhatsappStatus::Probable,
            default => WhatsappStatus::None,
        };

        return [
            'whatsapps' => $whatsapps,
            'whatsapp_status' => $status->value,
            'whatsapp_scope' => self::scope((array) ($prospect['branches'] ?? []), array_column($whatsapps, 'number')),
        ];
    }

    /** The number a person should try first, or null. */
    public static function best(array $whatsapps, array $phones): ?string
    {
        return $whatsapps[0]['number'] ?? ($phones[0]['number'] ?? null);
    }

    /**
     * @param  list<array<string, mixed>>  $branches
     * @param  list<string>  $whatsappNumbers
     */
    private static function scope(array $branches, array $whatsappNumbers): ?string
    {
        if (count($branches) < 2 || $whatsappNumbers === []) {
            return null;
        }

        $perBranch = [];
        foreach ($branches as $branch) {
            $numbers = array_values(array_intersect((array) ($branch['phones'] ?? []), $whatsappNumbers));
            if ($numbers !== []) {
                sort($numbers);
                $perBranch[] = implode(',', $numbers);
            }
        }

        if (count($perBranch) < 2) {
            // Several units, one WhatsApp found, attached to no unit in
            // particular: the business answers on one number.
            return count(array_unique($whatsappNumbers)) === 1 ? 'single' : null;
        }

        return count(array_unique($perBranch)) === 1 ? 'single' : 'per_branch';
    }

    /** @param  list<string>  $sources */
    private static function with(array $sources, string $source): array
    {
        return in_array($source, $sources, true) ? $sources : [...$sources, $source];
    }
}
