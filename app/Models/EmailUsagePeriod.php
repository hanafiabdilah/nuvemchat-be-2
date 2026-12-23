<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One workspace's campaign e-mails in one month — see CampaignEmailBilling. */
class EmailUsagePeriod extends Model
{
    protected $fillable = ['tenant_id', 'period', 'included_used', 'paid_used', 'attachment_bytes'];

    protected $attributes = ['included_used' => 0, 'paid_used' => 0, 'attachment_bytes' => 0];

    protected $casts = ['included_used' => 'integer', 'paid_used' => 'integer', 'attachment_bytes' => 'integer'];
}
