<?php

namespace App\Services\Email\Ses;

use App\Models\Broadcast;

/**
 * Checked by the pump before every batch of an SES campaign: the reasons the
 * whole campaign must stop, as opposed to one recipient failing.
 */
class SesCampaignGuard
{
    public static function check(Broadcast $broadcast): ?CampaignHalt
    {
        $tenant = $broadcast->tenant;

        if ($tenant?->email_sending_paused_at !== null) {
            return CampaignHalt::workspacePaused($tenant->email_sending_paused_reason);
        }

        $connection = $broadcast->getRelationValue('connection');

        if (! $connection || SesRouting::domainFor($connection) === null) {
            return CampaignHalt::routeUnavailable();
        }

        return null;
    }
}
