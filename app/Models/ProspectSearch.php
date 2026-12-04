<?php

namespace App\Models;

use App\Enums\Prospecting\SearchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One prospecting search: a segment in a city, optionally within a radius. */
class ProspectSearch extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'query',
        'cnaes',
        'include_secondary',
        'categories',
        'municipality_id',
        'municipality_name',
        'uf',
        'center_lat',
        'center_lng',
        'radius_km',
        'filters',
        'max_results',
        'status',
        'stats',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'cnaes' => 'array',
        'categories' => 'array',
        'include_secondary' => 'boolean',
        'filters' => 'array',
        'stats' => 'array',
        'status' => SearchStatus::class,
        'center_lat' => 'float',
        'center_lng' => 'float',
        'radius_km' => 'float',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function prospects(): HasMany
    {
        return $this->hasMany(Prospect::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function filter(string $key): bool
    {
        return (bool) ($this->filters[$key] ?? false);
    }

    /** Merge into `stats` without losing what another step already wrote. */
    public function addStats(array $values): void
    {
        $this->stats = [...($this->stats ?? []), ...$values];
    }

    public function addWarning(string $code): void
    {
        $warnings = $this->stats['warnings'] ?? [];

        if (! in_array($code, $warnings, true)) {
            $warnings[] = $code;
        }

        $this->addStats(['warnings' => $warnings]);
    }
}
