<?php

namespace App\Services\Prospecting;

use App\Enums\Crm\CustomerStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Models\Prospect;
use App\Models\User;
use App\Services\Crm\CustomerService;
use App\Services\Crm\LeadService;
use Illuminate\Support\Facades\DB;

/**
 * Turns a prospect into CRM records: a Lead (the business — its CNPJ,
 * website, address, segment) and a Customer with status "prospect" carrying
 * the number to call. A lead is always about a customer: that is who the
 * conversations, tasks and campaigns reach.
 *
 * Everything the search learnt that has no column of its own (branches,
 * every number with where it came from, the profiles) stays on the prospect,
 * which points at the lead (`prospects.lead_id`).
 */
class ProspectImporter
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly LeadService $leads,
    ) {}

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

            $customer = $this->customers->create($actor, [
                'name' => mb_substr($prospect->name, 0, 255),
                'phone' => $best,
                'email' => $email,
                'status' => CustomerStatus::Prospect->value,
                'source' => 'prospecting',
            ]);

            $lead = $this->leads->create($actor, [
                'customer_id' => $customer->id,
                'title' => mb_substr($prospect->name, 0, 255),
                'source' => 'prospecting',
                'tax_id' => $prospect->cnpj ?? $prospect->website_cnpj,
                'website' => $website['url'] ?? null,
                'email' => $email,
                'phone' => $best,
                'address' => $this->address($prospect),
                'industry' => $prospect->category !== null ? mb_substr($prospect->category, 0, 255) : null,
            ]);

            $prospect->update([
                'status' => ProspectStatus::Imported,
                'customer_id' => $customer->id,
                'lead_id' => $lead->id,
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
