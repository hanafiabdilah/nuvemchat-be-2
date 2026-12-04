<?php

namespace App\Services\Prospecting;

use App\Enums\Crm\CustomerStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Models\Company;
use App\Models\Prospect;
use App\Models\User;
use App\Services\Crm\CrmTimeline;
use App\Services\Crm\CustomerService;
use Illuminate\Support\Facades\DB;

/**
 * Turns a prospect into CRM records: a Company (the business) and a Customer
 * with status "prospect" carrying the number to call — the CRM's contact
 * lists, tasks and leads hang off customers, so a company alone would be a
 * name nobody can act on.
 *
 * Everything the search learnt that has no column of its own (branches,
 * every number with where it came from, the profiles) goes on the company's
 * timeline, so the person who picks it up reads the evidence, not only the
 * conclusion.
 */
class ProspectImporter
{
    public function __construct(private readonly CustomerService $customers) {}

    /** @return array{imported: int, skipped: int} */
    public function import(User $actor, iterable $prospects): array
    {
        $imported = 0;
        $skipped = 0;

        foreach ($prospects as $prospect) {
            if (! $prospect instanceof Prospect || $prospect->status !== ProspectStatus::New) {
                $skipped++;

                continue;
            }

            $this->importOne($actor, $prospect);
            $imported++;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    private function importOne(User $actor, Prospect $prospect): void
    {
        DB::transaction(function () use ($actor, $prospect) {
            $website = collect((array) $prospect->websites)->first(fn ($w) => WebLinks::classify($w['url']) === WebLinks::SITE);
            $best = ProspectContacts::best((array) $prospect->whatsapps, (array) $prospect->phones);
            $email = $prospect->emails[0]['address'] ?? null;

            $company = Company::create([
                'tenant_id' => $actor->tenant_id,
                'name' => mb_substr($prospect->name, 0, 255),
                'domain' => $website['domain'] ?? null,
                'industry' => $prospect->category !== null ? mb_substr($prospect->category, 0, 255) : null,
                'email' => $email,
                'phone' => $best,
                'website' => $website['url'] ?? null,
                'address' => $this->address($prospect),
            ]);

            CrmTimeline::record($company, CrmTimeline::CREATED, $actor, [
                'source' => 'prospecting',
                'prospect_search_id' => $prospect->prospect_search_id,
                'cnpj' => $prospect->cnpj ?? $prospect->website_cnpj,
                'legal_name' => $prospect->legal_name,
                'branches' => count((array) $prospect->branches),
                'whatsapp_scope' => $prospect->whatsapp_scope,
                'whatsapps' => (array) $prospect->whatsapps,
                'phones' => (array) $prospect->phones,
                'socials' => (array) $prospect->socials,
            ]);

            $customer = $this->customers->create($actor, [
                'name' => mb_substr($prospect->name, 0, 255),
                'phone' => $best,
                'email' => $email,
                'company_id' => $company->id,
                'status' => CustomerStatus::Prospect->value,
                'source' => 'prospecting',
            ]);

            $prospect->update([
                'status' => ProspectStatus::Imported,
                'company_id' => $company->id,
                'customer_id' => $customer->id,
                'imported_at' => now(),
            ]);
        });
    }

    private function address(Prospect $prospect): ?string
    {
        $line = implode(', ', array_filter([
            $prospect->address,
            $prospect->city !== null ? trim($prospect->city.($prospect->uf ? '/'.$prospect->uf : '')) : null,
            $prospect->postcode,
        ]));

        return $line !== '' ? mb_substr($line, 0, 1000) : null;
    }
}
