<?php

namespace App\Services\Email\Ses;

use App\Enums\Broadcast\Status;
use App\Events\BroadcastProgress;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Pauses one workspace's SES campaigns before its list hurts everyone.
 *
 * AWS reviews (and then suspends) a whole account at a 5% bounce rate or a
 * 0.1% complaint rate — and the account is the platform's, shared by every
 * workspace. A customer who uploads an old, bought or scraped list can push
 * the account there in one campaign. So each workspace is measured on its
 * own last 30 days, and the one that crosses the line stops sending through
 * SES until an operator looks (Back Office → Integrations → Amazon SES).
 *
 * The sample floor keeps a small first campaign from being judged on two
 * typos; the absolute floors keep one complaint from pausing anybody.
 */
class SesReputationGuard
{
    public const MIN_SENDS = 200;

    public const MAX_BOUNCE_RATE = 0.05;

    public const MIN_BOUNCES = 10;

    public const MAX_COMPLAINT_RATE = 0.003;

    public const MIN_COMPLAINTS = 3;

    /** @return array{sent: int, bounced: int, complained: int} */
    public static function stats(int $tenantId): array
    {
        $base = BroadcastRecipient::query()
            ->join('broadcasts', 'broadcasts.id', '=', 'broadcast_recipients.broadcast_id')
            ->where('broadcasts.tenant_id', $tenantId)
            ->where('broadcasts.delivery_route', SesRouting::SES)
            ->whereNotNull('broadcast_recipients.provider_message_id')
            ->where('broadcast_recipients.sent_at', '>=', now()->subDays(30));

        return [
            'sent' => (clone $base)->count(),
            'bounced' => (clone $base)->whereNotNull('broadcast_recipients.bounced_at')->count(),
            'complained' => (clone $base)->whereNotNull('broadcast_recipients.complained_at')->count(),
        ];
    }

    public static function evaluate(int $tenantId): void
    {
        $tenant = Tenant::find($tenantId);

        if (! $tenant || $tenant->email_sending_paused_at !== null) {
            return;
        }

        $stats = self::stats($tenantId);

        if ($stats['sent'] < self::MIN_SENDS) {
            return;
        }

        $bounceRate = $stats['bounced'] / $stats['sent'];
        $complaintRate = $stats['complained'] / $stats['sent'];

        $reason = match (true) {
            $stats['bounced'] >= self::MIN_BOUNCES && $bounceRate >= self::MAX_BOUNCE_RATE => sprintf('%.1f%% of the last 30 days\' e-mails bounced', $bounceRate * 100),
            $stats['complained'] >= self::MIN_COMPLAINTS && $complaintRate >= self::MAX_COMPLAINT_RATE => sprintf('%.2f%% of the last 30 days\' e-mails were marked as spam', $complaintRate * 100),
            default => null,
        };

        if ($reason === null) {
            return;
        }

        self::pause($tenant, $reason);
    }

    public static function pause(Tenant $tenant, string $reason): void
    {
        $tenant->forceFill([
            'email_sending_paused_at' => now(),
            'email_sending_paused_reason' => $reason,
        ])->save();

        Log::warning('SES: workspace e-mail campaigns paused for reputation', [
            'tenant_id' => $tenant->id,
            'reason' => $reason,
        ]);

        Broadcast::query()
            ->where('tenant_id', $tenant->id)
            ->where('delivery_route', SesRouting::SES)
            ->whereIn('status', [Status::Running, Status::Scheduled])
            ->get()
            ->each(function (Broadcast $broadcast) use ($reason) {
                $broadcast->update([
                    'status' => Status::Paused,
                    'error' => CampaignHalt::workspacePaused($reason)->reason,
                ]);

                broadcast(new BroadcastProgress($broadcast));
            });
    }

    public static function lift(Tenant $tenant): void
    {
        $tenant->forceFill([
            'email_sending_paused_at' => null,
            'email_sending_paused_reason' => null,
        ])->save();
    }
}
