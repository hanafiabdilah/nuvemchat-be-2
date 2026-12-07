<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named weekly schedule in the workspace's library (Settings → Service
 * hours). Connections link to one; each linked connection carries a copy in
 * `connections.service_hours`, which is what runtime reads. Saving goes through
 * App\Services\ServiceHours\ServiceHourSchedules so the copies never drift.
 */
class ServiceHourSchedule extends Model
{
    protected $fillable = [
        'tenant_id',
        'name',
        'timezone',
        'days',
        'away_message',
    ];

    protected $casts = [
        'days' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }
}
