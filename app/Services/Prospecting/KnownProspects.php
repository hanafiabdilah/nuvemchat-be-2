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
 */
class KnownProspects
{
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
            $known = $this->match($prospect, $customers, $leads, $contacts);

            if ($known === null && $prospect->status === ProspectStatus::Known) {
                continue;
            }

            if ($known !== null) {
                $prospect->known = $known;
                $prospect->status = ProspectStatus::Known;
                $prospect->save();
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function match(Prospect $prospect, $customers, $leads, $contacts): ?array
    {
        $variants = [];
        foreach ($this->numbersOf($prospect) as $number) {
            foreach (PhoneVariants::of($number) as $variant) {
                $variants[$variant] = $number;
            }
        }

        $cnpj = preg_replace('/\D/', '', (string) ($prospect->cnpj ?? $prospect->website_cnpj));

        if ($cnpj !== '' && ($lead = $leads->first(fn (Lead $l) => $l->tax_id !== null && preg_replace('/\D/', '', $l->tax_id) === $cnpj))) {
            return ['type' => 'lead', 'id' => $lead->id, 'name' => $lead->title, 'reason' => 'cnpj', 'value' => $cnpj];
        }

        foreach ($this->domainsOf($prospect) as $domain) {
            if ($lead = $leads->first(fn (Lead $l) => $l->domain !== null && $l->domain === $domain)) {
                return ['type' => 'lead', 'id' => $lead->id, 'name' => $lead->title, 'reason' => 'domain', 'value' => $domain];
            }
        }

        foreach ($customers as $customer) {
            if (isset($variants[$customer->phone])) {
                return ['type' => 'customer', 'id' => $customer->id, 'name' => $customer->name, 'reason' => 'phone', 'value' => $variants[$customer->phone]];
            }
        }

        foreach ($leads as $lead) {
            if ($lead->phone !== null && isset($variants[$lead->phone])) {
                return ['type' => 'lead', 'id' => $lead->id, 'name' => $lead->title, 'reason' => 'phone', 'value' => $variants[$lead->phone]];
            }
        }

        foreach ($contacts as $contact) {
            if (isset($variants[$contact->external_id])) {
                return $contact->customer_id
                    ? ['type' => 'customer', 'id' => $contact->customer_id, 'name' => $contact->name, 'reason' => 'phone', 'value' => $variants[$contact->external_id]]
                    : ['type' => 'contact', 'id' => $contact->id, 'name' => $contact->name, 'reason' => 'phone', 'value' => $variants[$contact->external_id]];
            }
        }

        return null;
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
