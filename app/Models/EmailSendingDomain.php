<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A workspace's domain registered in the platform's Amazon SES account.
 *
 * `status` is SES's verdict on the DKIM records: only `verified` lets a
 * campaign from an address on this domain go through SES.
 */
class EmailSendingDomain extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_FAILED = 'failed';

    public const STATUS_TEMPORARY_FAILURE = 'temporary_failure';

    protected $fillable = ['tenant_id', 'domain', 'status', 'dkim_tokens', 'verified_at', 'last_checked_at'];

    protected $casts = [
        'dkim_tokens' => 'array',
        'verified_at' => 'datetime',
        'last_checked_at' => 'datetime',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    /**
     * The records the customer has to publish. DKIM is what SES checks; the
     * DMARC line is a recommendation — Gmail and Yahoo require one from bulk
     * senders, and without it a verified domain still lands in spam.
     *
     * @return list<array{type: string, name: string, value: string, required: bool}>
     */
    public function dnsRecords(): array
    {
        $records = array_map(fn (string $token) => [
            'type' => 'CNAME',
            'name' => "{$token}._domainkey.{$this->domain}",
            'value' => "{$token}.dkim.amazonses.com",
            'required' => true,
        ], array_values($this->dkim_tokens ?? []));

        $records[] = [
            'type' => 'TXT',
            'name' => "_dmarc.{$this->domain}",
            'value' => 'v=DMARC1; p=none;',
            'required' => false,
        ];

        return $records;
    }
}
