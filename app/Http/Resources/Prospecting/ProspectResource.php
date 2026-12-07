<?php

namespace App\Http\Resources\Prospecting;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Prospect */
class ProspectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'search_id' => $this->prospect_search_id,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'cnpj' => $this->cnpj,
            'cnpj_root' => $this->cnpj_root,
            'website_cnpj' => $this->website_cnpj,
            'category' => $this->category,
            'size' => $this->size,
            'is_mei' => $this->is_mei,
            'address' => $this->address,
            'city' => $this->city,
            'uf' => $this->uf,
            'postcode' => $this->postcode,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'sources' => $this->sources ?? [],
            'branches' => $this->branches ?? [],
            'phones' => $this->phones ?? [],
            'emails' => $this->emails ?? [],
            'websites' => $this->websites ?? [],
            'socials' => $this->socials ?? [],
            'whatsapps' => $this->whatsapps ?? [],
            'whatsapp_status' => $this->whatsapp_status->value,
            'whatsapp_scope' => $this->whatsapp_scope,
            'known' => $this->known,
            // Whose portfolio it is already in (ProspectOwners); null when nobody's or not read.
            'portfolio' => $this->relationLoaded('portfolio') ? $this->getRelation('portfolio') : null,
            'status' => $this->status->value,
            'crawl_status' => $this->crawl_status->value,
            'crawl_error' => $this->crawl_error,
            'crawl_pages' => $this->crawl_pages ?? [],
            'company_id' => $this->company_id,
            'lead_id' => $this->lead_id,
            'customer_id' => $this->customer_id,
            'imported_at' => $this->imported_at?->toIso8601String(),
        ];
    }
}
