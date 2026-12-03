<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A workspace's AI reports: whether resolved conversations are analysed, the
 * key and model the analyst runs on (and the hub agent that carries them), and
 * what the business sells. One row per workspace.
 *
 * Deliberately not an `ai_hub_agents` row — see the migration that creates the
 * table.
 */
class InsightSetting extends Model
{
    protected $fillable = [
        'tenant_id',
        'enabled',
        'enabled_at',
        'ai_hub_provider_credential_id',
        'model',
        'hub_agent_id',
        'agent_external_id',
        'agent_hash',
        'knowledge_hash',
        'knowledge_ids',
        'business_description',
        'average_ticket_cents',
        'sale_definition',
        'service_standards',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'enabled_at' => 'datetime',
        'average_ticket_cents' => 'integer',
        'knowledge_ids' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function providerCredential(): BelongsTo
    {
        return $this->belongsTo(AiHubProviderCredential::class, 'ai_hub_provider_credential_id');
    }

    /**
     * A key and a model are chosen and the agent exists at the hub. The
     * credential going away (deleted, which nulls the column) puts the
     * workspace back to "not set up" instead of failing at the hub.
     */
    public function hasKey(): bool
    {
        return $this->ai_hub_provider_credential_id !== null
            && filled($this->model)
            && filled($this->agent_external_id);
    }

    /** Switched on and able to run. */
    public function isActive(): bool
    {
        return $this->enabled && $this->hasKey();
    }

    /** Runs are billed to the prepaid balance. */
    public function isRented(): bool
    {
        return (bool) $this->providerCredential?->isRented();
    }
}
