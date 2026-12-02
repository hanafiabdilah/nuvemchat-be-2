<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A summary somebody asked the AI to write over a period's figures. Stored so
 * it can be opened again without being paid for twice.
 */
class InsightReport extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'period_from',
        'period_to',
        'filters',
        'locale',
        'content',
        'hub_run_id',
        'cost_usd',
    ];

    protected $casts = [
        'period_from' => 'date',
        'period_to' => 'date',
        'filters' => 'array',
        'content' => 'array',
        'cost_usd' => 'float',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
