<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One spreadsheet brought into the CRM (customers or leads), and what it
 * created — the records carry `import_batch_id`. Kept after an undo: the
 * history says what happened, and `undo_result` says what was taken back.
 */
class CrmImportBatch extends Model
{
    public const KIND_CUSTOMERS = 'customers';

    public const KIND_LEADS = 'leads';

    protected $fillable = [
        'tenant_id', 'user_id', 'kind', 'file_name',
        'created_count', 'updated_count', 'skipped_count',
        'reconstructed', 'audit_log_id',
        'undone_at', 'undone_by_user_id', 'undo_result',
    ];

    protected $casts = [
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'skipped_count' => 'integer',
        'reconstructed' => 'boolean',
        'undone_at' => 'datetime',
        'undo_result' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by_user_id');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'import_batch_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'import_batch_id');
    }
}
