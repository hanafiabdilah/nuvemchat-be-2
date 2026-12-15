<?php

namespace App\Models;

use App\Enums\Customer\ProspectStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The follow-up of one prospect — see App\Services\Customers\Prospects.
 */
class ProspectRecovery extends Model
{
    protected $fillable = ['tenant_id', 'status', 'admin_id', 'note', 'auto_message', 'messaged_at'];

    protected $attributes = [
        'status' => 'new',
        'auto_message' => true,
    ];

    protected $casts = [
        'status' => ProspectStatus::class,
        'auto_message' => 'boolean',
        'messaged_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The person following them up, if anyone took it. */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
