<?php

namespace App\Http\Resources\Prospecting;

use App\Services\Prospecting\ProspectingCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ProspectSearch */
class ProspectSearchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'query' => $this->query,
            'cnaes' => array_map(fn (string $id) => ['id' => $id, 'name' => ProspectingCatalog::cnaeName($id)], (array) $this->cnaes),
            'include_secondary' => $this->include_secondary,
            'categories' => array_map(fn (string $id) => ['id' => $id, 'name' => ProspectingCatalog::categoryName($id)], (array) $this->categories),
            'municipality' => ['id' => $this->municipality_id, 'name' => $this->municipality_name, 'uf' => $this->uf],
            'radius_km' => $this->radius_km,
            'center' => $this->center_lat !== null ? ['lat' => $this->center_lat, 'lng' => $this->center_lng] : null,
            'filters' => (object) ($this->filters ?? []),
            'max_results' => $this->max_results,
            'billing' => [
                'price_cents' => (int) $this->price_cents,
                'currency' => $this->currency,
                'charged_cents' => (int) $this->charged_cents,
                'refunded_cents' => (int) $this->refunded_cents,
                'billed_count' => $this->billed_count,
            ],
            'status' => $this->status->value,
            'stats' => (object) ($this->stats ?? []),
            'user' => $this->whenLoaded('user', fn () => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null),
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
