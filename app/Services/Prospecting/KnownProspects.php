<?php

namespace App\Services\Prospecting;

use App\Enums\Prospecting\ProspectStatus;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Prospect;
use App\Support\PhoneVariants;

/**
 * Whether the workspace already knows a prospect: a lead with its website
 * domain, CNPJ or phone, a customer or a channel contact with one of its numbers.
 *
 * Known prospects stay on the list — the person running the search should see
 * "that one is already a customer" rather than wonder where it went — but they
 * are never imported twice and are not counted as new.
 *
 * Every record it matches is kept (`known.matches`), not only the first: one
 * business can be Fábio's lead and a contact on Giseli's number at once, and
 * ProspectOwners names everyone whose portfolio it is in from that list.
 */
class KnownProspects
{
    /** How many matched records are kept per prospect; past this it is noise, not a portfolio. */
    private const MAX_MATCHES = 10;

    /**
     * @param  iterable<Prospect>  $prospects
     */
    public function mark(int $tenantId, iterable $prospects): void
    {
        $prospects = collect($prospects)->filter(fn (Prospect $p) => in_array($p->status, [ProspectStatus::New, ProspectStatus::Known], true))->values();

        if ($prospects->isEmpty()) {
            return;
        }

        $numbers = [];
        $domains = [];

        foreach ($prospects as $prospect) {
            foreach ($this->numbersOf($prospect) as $number) {
                foreach (PhoneVariants::of($number) as $variant) {
                    $numbers[$variant] = true;
                }
            }
            foreach ($this->domainsOf($prospect) as $domain) {
                $domains[$domain] = true;
            }
        }

        $numbers = array_keys($numbers);
        $domains = array_keys($domains);

        $customers = $numbers === [] ? collect() : Customer::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('phone', $numbers)
            ->get(['id', 'name', 'phone']);

        $cnpjs = $prospects->map(fn (Prospect $p) => $p->cnpj ?? $p->website_cnpj)->filter()->unique()->values()->all();

        // A lead's website is a URL, so its domain is read here; the rest
        // match in the query.
        $leads = Lead::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($numbers, $cnpjs, $domains) {
                $q->whereRaw('1 = 0');
                if ($numbers !== []) {
                    $q->orWhereIn('phone', $numbers);
                }
                // Typed by people, so maybe with punctuation: compared as digits below.
                if ($cnpjs !== []) {
                    $q->orWhereNotNull('tax_id');
                }
                if ($domains !== []) {
                    $q->orWhereNotNull('website');
                }
            })
            ->get(['id', 'title', 'website', 'phone', 'tax_id'])
            ->each(fn (Lead $lead) => $lead->setAttribute('domain', self::domainOf($lead->website)));

        $contacts = $numbers === [] ? collect() : Contact::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('external_id', $numbers)
            ->get(['id', 'name', 'external_id', 'customer_id']);

        foreach ($prospects as $prospect) {
            $matches = $this->matches($prospect, $customers, $leads, $contacts);

            if ($matches === [] && $prospect->status === ProspectStatus::Known) {
                continue;
            }

            if ($matches !== []) {
                $prospect->known = [
                    ...$matches[0],
                    'matches' => array_map(fn (array $m) => ['type' => $m['type'], 'id' => $m['id']], array_slice($matches, 0, self::MAX_MATCHES)),
                ];
                $prospect->status = ProspectStatus::Known;
                $prospect->save();
            }
        }
    }

    /**
     * Every record the prospect matches, strongest evidence first (CNPJ, then
     * domain, then phone), each record once.
     *
     * @return list<array<string, mixed>>
     */
    private function matches(Prospect $prospect, $customers, $leads, $contacts): array
    {
        $variants = [];
        foreach ($this->numbersOf($prospect) as $number) {
            foreach (PhoneVariants::of($number) as $variant) {
                $variants[$variant] = $number;
            }
        }

        $found = [];
        $add = function (string $type, int $id, ?string $name, string $reason, string $value) use (&$found) {
            $found[$type.':'.$id] ??= ['type' => $type, 'id' => $id, 'name' => $name, 'reason' => $reason, 'value' => $value];
        };

        $cnpj = preg_replace('/\D/', '', (string) ($prospect->cnpj ?? $prospect->website_cnpj));

        if ($cnpj !== '') {
            foreach ($leads as $lead) {
                if ($lead->tax_id !== null && preg_replace('/\D/', '', $lead->tax_id) === $cnpj) {
                    $add('lead', $lead->id, $lead->title, 'cnpj', $cnpj);
                }
            }
        }

        foreach ($this->domainsOf($prospect) as $domain) {
            foreach ($leads as $lead) {
                if ($lead->domain !== null && $lead->domain === $domain) {
                    $add('lead', $lead->id, $lead->title, 'domain', $domain);
                }
            }
        }

        foreach ($customers as $customer) {
            if (isset($variants[$customer->phone])) {
                $add('customer', $customer->id, $customer->name, 'phone', $variants[$customer->phone]);
            }
        }

        foreach ($leads as $lead) {
            if ($lead->phone !== null && isset($variants[$lead->phone])) {
                $add('lead', $lead->id, $lead->title, 'phone', $variants[$lead->phone]);
            }
        }

        foreach ($contacts as $contact) {
            if (isset($variants[$contact->external_id])) {
                $contact->customer_id
                    ? $add('customer', $contact->customer_id, $contact->name, 'phone', $variants[$contact->external_id])
                    : $add('contact', $contact->id, $contact->name, 'phone', $variants[$contact->external_id]);
            }
        }

        return array_values($found);
    }

    /** @return list<string> */
    private function numbersOf(Prospect $prospect): array
    {
        return array_values(array_unique([
            ...array_column((array) $prospect->phones, 'number'),
            ...array_column((array) $prospect->whatsapps, 'number'),
        ]));
    }

    /** The domain a lead's website is compared by — the same reading as a prospect's. */
    private static function domainOf(?string $website): ?string
    {
        if ($website === null || trim($website) === '') {
            return null;
        }

        return WebLinks::businessDomain(str_contains($website, '://') ? $website : 'https://'.$website);
    }

    /** @return list<string> */
    private function domainsOf(Prospect $prospect): array
    {
        return array_values(array_unique(array_filter(array_column((array) $prospect->websites, 'domain'))));
    }
}
