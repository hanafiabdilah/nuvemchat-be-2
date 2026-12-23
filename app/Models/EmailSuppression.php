<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An address campaigns skip. `tenant_id` null = every workspace (a hard
 * bounce); otherwise only that workspace (a complaint or an unsubscribe).
 */
class EmailSuppression extends Model
{
    public const HARD_BOUNCE = 'hard_bounce';

    public const COMPLAINT = 'complaint';

    public const UNSUBSCRIBE = 'unsubscribe';

    protected $fillable = ['tenant_id', 'address', 'reason', 'broadcast_id', 'detail'];
}
