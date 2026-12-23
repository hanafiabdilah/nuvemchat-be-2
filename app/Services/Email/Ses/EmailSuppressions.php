<?php

namespace App\Services\Email\Ses;

use App\Models\Contact;
use App\Models\EmailSuppression;

/**
 * Addresses a campaign must not reach.
 *
 * A hard bounce is recorded for everyone (the mailbox does not exist, for any
 * sender), a complaint or an unsubscribe only for the workspace it was about —
 * the person asked one business to stop, not every business on the platform.
 * Checked before a send is paid for, on both roads (SES and SMTP).
 */
class EmailSuppressions
{
    public static function normalize(string $address): string
    {
        return strtolower(trim($address));
    }

    public static function blocks(int $tenantId, string $address): ?string
    {
        return EmailSuppression::query()
            ->where('address', self::normalize($address))
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))
            ->orderByRaw('tenant_id IS NULL DESC')
            ->value('reason');
    }

    public static function add(?int $tenantId, string $address, string $reason, ?int $broadcastId = null, ?string $detail = null): void
    {
        $address = self::normalize($address);

        if ($address === '') {
            return;
        }

        $exists = EmailSuppression::query()
            ->where('address', $address)
            ->where('tenant_id', $tenantId)
            ->exists();

        if (! $exists) {
            EmailSuppression::query()->create([
                'tenant_id' => $tenantId,
                'address' => $address,
                'reason' => $reason,
                'broadcast_id' => $broadcastId,
                'detail' => $detail !== null ? mb_substr($detail, 0, 500) : null,
            ]);
        }

        // Every contact of the workspace at that address stops getting
        // campaigns too, so the contact book shows the same truth. A hard
        // bounce is the platform's record, not a choice the contact made, so
        // it does not touch anybody's contact.
        if ($tenantId !== null) {
            Contact::query()
                ->where('tenant_id', $tenantId)
                ->where('external_id', $address)
                ->whereNull('broadcast_opted_out_at')
                ->update(['broadcast_opted_out_at' => now()]);
        }
    }
}
