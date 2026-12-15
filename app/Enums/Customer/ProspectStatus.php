<?php

namespace App\Enums\Customer;

/**
 * Where a person's attempt to win a prospect back stands. Only what somebody
 * decides is stored: "recovered" is not here because it is a fact — they paid
 * for a plan — and Prospects::recovered() reads it as one.
 */
enum ProspectStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Lost = 'lost';
}
