<?php

namespace App\Models;

use App\Enums\FeedSpark\FeedSparkTransferStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeedSparkTransfer extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'external_id',
        'amount_cents',
        'reference',
        'status',
        'attempts',
        'feed_spark_transfer_id',
        'error_code',
        'last_attempt_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => FeedSparkTransferStatus::class,
            'amount_cents' => 'integer',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The credit ledger row this transfer was paid with. */
    public function ledgerReference(): string
    {
        return 'feed-spark:'.$this->reference;
    }
}
