<?php

namespace App\Services\Prospecting;

/**
 * Turns what both sources found into one row per business.
 *
 * Two places are the same business when:
 *  - they share a CNPJ root (the 8 digits every branch of a company shares) —
 *    the only certain link, and the one that counts branches;
 *  - they share a phone number;
 *  - one's website domain is the other's website or e-mail domain;
 *  - two Overture places carry the same name (a chain's units in one city);
 *  - an Overture place and a CNPJ office carry the same name AND sit at the
 *    same postcode or within 300 m — a name alone is how two "Info Center"
 *    shops become one.
 *
 * ⚠️ A business never ends up with two CNPJ roots: a union that would join two
 * different companies is refused. Without that rule one shared phone — the
 * accountant's, which the register is full of — chains unrelated companies
 * together through any place that touches both.
 */
class ProspectMerger
{
    /** Words that say nothing about which business it is. */
    private const NOISE = [
        'ltda', 'me', 'epp', 'eireli', 'sa', 'ss', 'mei', 'cia', 'comercio', 'comercial', 'servicos', 'servico',
        'de', 'da', 'do', 'das', 'dos', 'e', 'em', 'the', 'and', 'loja', 'filial', 'matriz', 'unidade',
    ];

    /** A phone in more register rows than this is an accountant's, not a link. */
    private const SHARED_PHONE_LIMIT = 3;

    /** @var array<int, int> */
    private array $parent = [];

    /** @var array<int, string|null> component root → its CNPJ root */
    private array $cnpjOf = [];

    /** @var array<string, array<string, true>> phone → the CNPJ roots listing it */
    private array $rootsByPhone = [];

    /**
     * @param  list<FoundPlace>  $places  both sources, in any order
     * @return list<array<string, mixed>> prospect attributes, best first
     */
    public function merge(array $places, int $limit): array
    {
        $places = array_values($places);
        $this->parent = array_keys($places);
        $this->cnpjOf = array_map(fn (FoundPlace $p) => $p->cnpjRoot(), $places);
        $this->rootsByPhone = [];

        foreach ($places as $place) {
            if ($place->cnpjRoot() !== null) {
                foreach ($place->phones as $number) {
                    $this->rootsByPhone[$number][$place->cnpjRoot()] = true;
                }
            }
        }

        // Certain links first, so the guard sees each company whole before
        // any weaker link is considered.
        $this->linkBy($places, fn (FoundPlace $p) => $p->cnpjRoot() !== null ? ['root:'.$p->cnpjRoot()] : []);
        $this->linkBy($places, fn (FoundPlace $p) => array_map(fn ($n) => 'phone:'.$n, $this->linkablePhones($p)));
        $this->linkBy($places, fn (FoundPlace $p) => array_map(fn ($d) => 'domain:'.$d, $this->domains($p)));
        $this->linkBy($places, fn (FoundPlace $p) => $p->source === 'overture' && ($n = self::nameKey($p->name)) !== null ? ['name:'.$n] : []);
        $this->linkNamesAcrossSources($places);

        $groups = [];
        foreach ($places as $i => $place) {
            $groups[$this->find($i)][] = $place;
        }

        $prospects = array_map(fn (array $group) => $this->prospect($group), array_values($groups));

        usort($prospects, fn (array $a, array $b) => [count($b['sources']), $b['_score'], $a['name']] <=> [count($a['sources']), $a['_score'], $b['name']]);

        return array_map(function (array $p) {
            unset($p['_score']);

            return $p;
        }, array_slice($prospects, 0, $limit));
    }

    /** "Brunline Informática Ltda." → "brunline informatica"; null when nothing distinctive is left. */
    public static function nameKey(string $name): ?string
    {
        $words = array_filter(
            explode(' ', ProspectingCatalog::fold($name)),
            fn (string $w) => $w !== '' && ! in_array($w, self::NOISE, true),
        );
        $key = implode(' ', $words);

        return strlen($key) >= 4 ? $key : null;
    }

    /**
     * @param  list<FoundPlace>  $places
     * @param  callable(FoundPlace): list<string>  $keys
     */
    private function linkBy(array $places, callable $keys): void
    {
        $first = [];

        foreach ($places as $i => $place) {
            foreach ($keys($place) as $key) {
                if (isset($first[$key])) {
                    $this->union($first[$key], $i);
                } else {
                    $first[$key] = $i;
                }
            }
        }
    }

    /** @param  list<FoundPlace>  $places */
    private function linkNamesAcrossSources(array $places): void
    {
        $offices = array_filter($places, fn (FoundPlace $p) => $p->source === 'cnpj');

        foreach ($places as $i => $place) {
            if ($place->source !== 'overture' || ($key = self::nameKey($place->name)) === null) {
                continue;
            }

            foreach ($offices as $j => $office) {
                $names = array_filter([self::nameKey($office->name), $office->legalName ? self::nameKey($office->legalName) : null]);

                if (! $this->namesMatch($key, $names)) {
                    continue;
                }

                $samePostcode = $place->postcodeDigits() !== null && $place->postcodeDigits() === $office->postcodeDigits();
                $near = $place->lat !== null && $office->lat !== null
                    && SearchArea::distanceKm($place->lat, $place->lng, $office->lat, $office->lng) <= 0.3;

                if ($samePostcode || $near) {
                    $this->union($i, $j);
                }
            }
        }
    }

    /** @param  list<string>  $names */
    private function namesMatch(string $key, array $names): bool
    {
        foreach ($names as $name) {
            if ($name === $key || (strlen($key) >= 6 && str_contains($name, $key)) || (strlen($name) >= 6 && str_contains($key, $name))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function linkablePhones(FoundPlace $place): array
    {
        return array_values(array_unique(array_filter(
            [...$place->phones, ...$place->whatsapps],
            fn (string $n) => count($this->rootsByPhone[$n] ?? []) <= self::SHARED_PHONE_LIMIT,
        )));
    }

    /** @return list<string> */
    private function domains(FoundPlace $place): array
    {
        $domains = [];

        foreach ($place->websites as $url) {
            if ($domain = WebLinks::businessDomain($url)) {
                $domains[] = $domain;
            }
        }

        foreach ($place->emails as $email) {
            if ($domain = WebLinks::emailDomain($email)) {
                $domains[] = $domain;
            }
        }

        return array_values(array_unique($domains));
    }

    private function find(int $i): int
    {
        while ($this->parent[$i] !== $i) {
            $this->parent[$i] = $this->parent[$this->parent[$i]];
            $i = $this->parent[$i];
        }

        return $i;
    }

    private function union(int $a, int $b): void
    {
        $ra = $this->find($a);
        $rb = $this->find($b);

        if ($ra === $rb) {
            return;
        }

        $ca = $this->cnpjOf[$ra] ?? null;
        $cb = $this->cnpjOf[$rb] ?? null;

        if ($ca !== null && $cb !== null && $ca !== $cb) {
            return;
        }

        $this->parent[$rb] = $ra;
        $this->cnpjOf[$ra] = $ca ?? $cb;
    }

    /**
     * @param  list<FoundPlace>  $group
     * @return array<string, mixed>
     */
    private function prospect(array $group): array
    {
        $offices = array_values(array_filter($group, fn (FoundPlace $p) => $p->source === 'cnpj'));
        $listings = array_values(array_filter($group, fn (FoundPlace $p) => $p->source === 'overture'));
        usort($offices, fn (FoundPlace $a, FoundPlace $b) => [$b->head ? 1 : 0, $a->sourceId] <=> [$a->head ? 1 : 0, $b->sourceId]);
        usort($listings, fn (FoundPlace $a, FoundPlace $b) => ($b->confidence ?? 0) <=> ($a->confidence ?? 0));

        $branches = [];
        foreach ($offices as $office) {
            $branches[] = $this->branch($office);
        }

        foreach ($listings as $listing) {
            $at = $this->matchingBranch($branches, $listing);

            if ($at === null) {
                $branches[] = $this->branch($listing);

                continue;
            }

            $branches[$at]['sources'] = array_values(array_unique([...$branches[$at]['sources'], 'overture']));
            $branches[$at]['overture_id'] ??= $listing->sourceId;
            $branches[$at]['phones'] = array_values(array_unique([...$branches[$at]['phones'], ...$listing->phones, ...$listing->whatsapps]));
            $branches[$at]['lat'] ??= $listing->lat;
            $branches[$at]['lng'] ??= $listing->lng;
        }

        $main = $offices[0] ?? $listings[0];
        $listing = $listings[0] ?? null;

        $phones = $whatsapps = $emails = $websites = $socials = [];

        foreach ($group as $place) {
            foreach ($place->phones as $number) {
                ProspectContacts::addPhone($phones, $number, $place->source);
            }
            foreach ($place->whatsapps as $number) {
                ProspectContacts::addPhone($phones, $number, $place->source);
                ProspectContacts::addWhatsapp($whatsapps, $number, $place->source);
            }
            foreach ($place->emails as $email) {
                ProspectContacts::addEmail($emails, $email, $place->source);
            }
            foreach ($place->websites as $url) {
                ProspectContacts::addWebsite($websites, $url, $place->source);
            }
            foreach ($place->socials as $url) {
                ProspectContacts::addSocial($socials, $url, $place->source);
            }
        }

        // The register's e-mail domain is the likeliest website a business
        // with no listed site has.
        foreach ($emails as $email) {
            if ($websites === [] && ($domain = WebLinks::emailDomain($email['address']))) {
                ProspectContacts::addWebsite($websites, 'https://'.$domain, 'email');
            }
        }

        $prospect = [
            // The register's trade name is what the owner chose; a listing's
            // name is what customers see — either beats the legal name.
            'name' => $offices !== [] && $offices[0]->name !== $offices[0]->legalName
                ? $offices[0]->name
                : ($listing?->name ?? $main->name),
            'legal_name' => $offices[0]->legalName ?? null,
            'cnpj_root' => ($offices[0] ?? null)?->cnpjRoot(),
            'cnpj' => $offices[0]->cnpj ?? null,
            'category' => $offices[0]->category ?? $listing?->category,
            'size' => $offices[0]->size ?? null,
            'is_mei' => $offices[0]->mei ?? null,
            'address' => $main->address ?? $listing?->address,
            'city' => $main->city ?? $listing?->city,
            'uf' => $main->uf ?? $listing?->uf,
            'postcode' => $main->postcode ?? $listing?->postcode,
            'lat' => $main->lat ?? $listing?->lat,
            'lng' => $main->lng ?? $listing?->lng,
            'sources' => array_values(array_unique(array_map(fn (FoundPlace $p) => $p->source, $group))),
            'branches' => $branches,
            'phones' => $phones,
            'emails' => $emails,
            'websites' => $websites,
            'socials' => $socials,
            'whatsapps' => $whatsapps,
            '_score' => count($whatsapps) * 3 + count($websites) * 2 + count($phones) + ($listing?->confidence ?? 0),
        ];

        return [...$prospect, ...ProspectContacts::verdict($prospect)];
    }

    /** @return array<string, mixed> */
    private function branch(FoundPlace $place): array
    {
        return [
            'source' => $place->source,
            'sources' => [$place->source],
            'cnpj' => $place->cnpj,
            'head' => $place->head,
            'overture_id' => $place->source === 'overture' ? $place->sourceId : null,
            'name' => $place->name,
            'address' => $place->address,
            'postcode' => $place->postcode,
            'lat' => $place->lat,
            'lng' => $place->lng,
            'phones' => array_values(array_unique([...$place->phones, ...$place->whatsapps])),
        ];
    }

    /** @param  list<array<string, mixed>>  $branches */
    private function matchingBranch(array $branches, FoundPlace $listing): ?int
    {
        $numbers = [...$listing->phones, ...$listing->whatsapps];

        foreach ($branches as $i => $branch) {
            if ($branch['source'] !== 'cnpj') {
                continue;
            }

            $samePostcode = $listing->postcodeDigits() !== null
                && $listing->postcodeDigits() === preg_replace('/\D/', '', (string) $branch['postcode']);

            if ($samePostcode || array_intersect($numbers, $branch['phones']) !== []) {
                return $i;
            }
        }

        return null;
    }
}
