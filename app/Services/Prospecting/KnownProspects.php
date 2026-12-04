<?php

namespace App\Services\Prospecting;

use App\Enums\Prospecting\ProspectStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\Prospect;
use App\Support\PhoneVariants;

/**
 * Whether the workspace already knows a prospect: a company with its website
 * domain or phone, a customer or a channel contact with one of its numbers.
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

        $companies = Company::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($numbers, $domains) {
                $q->whereRaw('1 = 0');
                if ($domains !== []) {
                    $q->orWhereIn('domain', $domains);
                }
                if ($numbers !== []) {
                    $q->orWhereIn('phone', $numbers);
                }
            })
            ->get(['id', 'name', 'domain', 'phone']);

        $contacts = $numbers === [] ? collect() : Contact::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('external_id', $numbers)
            ->get(['id', 'name', 'external_id', 'customer_id']);

        foreach ($prospects as $prospect) {
            $known = $this->match($prospect, $customers, $companies, $contacts);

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
    private function match(Prospect $prospect, $customers, $companies, $contacts): ?array
    {
        $variants = [];
        foreach ($this->numbersOf($prospect) as $number) {
            foreach (PhoneVariants::of($number) as $variant) {
                $variants[$variant] = $number;
            }
        }

        foreach ($this->domainsOf($prospect) as $domain) {
            if ($company = $companies->first(fn (Company $c) => $c->domain !== null && strtolower($c->domain) === $domain)) {
                return ['type' => 'company', 'id' => $company->id, 'name' => $company->name, 'reason' => 'domain', 'value' => $domain];
            }
        }

        foreach ($customers as $customer) {
            if (isset($variants[$customer->phone])) {
                return ['type' => 'customer', 'id' => $customer->id, 'name' => $customer->name, 'reason' => 'phone', 'value' => $variants[$customer->phone]];
            }
        }

        foreach ($companies as $company) {
            if ($company->phone !== null && isset($variants[$company->phone])) {
                return ['type' => 'company', 'id' => $company->id, 'name' => $company->name, 'reason' => 'phone', 'value' => $variants[$company->phone]];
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

    /** @return list<string> */
    private function domainsOf(Prospect $prospect): array
    {
        return array_values(array_unique(array_filter(array_column((array) $prospect->websites, 'domain'))));
    }
}
