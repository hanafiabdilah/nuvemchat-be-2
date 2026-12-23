<?php

namespace App\Services\Email\Ses;

use App\Events\BroadcastProgress;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Tenant;
use Illuminate\Support\Facades\URL;

/**
 * The "stop sending me this" link every campaign e-mail carries.
 *
 * The URL is a signed route naming the recipient row, so it needs no table of
 * tokens and cannot be forged to unsubscribe somebody else. It is served from
 * the platform host (PlatformUrl), never a country domain, because it lives in
 * the recipient's mailbox for years.
 *
 * Mail clients and security scanners fetch links on their own, so a GET only
 * shows a confirmation button; the unsubscribe happens on POST — which is also
 * what Gmail's one-click (List-Unsubscribe-Post) sends.
 */
class CampaignUnsubscribe
{
    public static function url(BroadcastRecipient $recipient): string
    {
        return URL::signedRoute('email.unsubscribe', ['recipient' => $recipient->id]);
    }

    public static function forRecipient(Broadcast $broadcast, BroadcastRecipient $recipient, bool $viaSes): CampaignEmail
    {
        $locale = self::localeFor($broadcast->tenant);

        return new CampaignEmail(
            tenantId: (int) $broadcast->tenant_id,
            broadcastId: (int) $broadcast->id,
            recipientId: (int) $recipient->id,
            unsubscribeUrl: self::url($recipient),
            footerText: __('email_campaigns.footer', [], $locale),
            footerLink: __('email_campaigns.footer_link', [], $locale),
            viaSes: $viaSes,
        );
    }

    public static function localeFor(?Tenant $tenant): string
    {
        $locale = $tenant?->market?->default_locale ?: 'pt_BR';

        return in_array($locale, ['pt_BR', 'en', 'id'], true) ? $locale : 'en';
    }

    /** Idempotent: a second click (or Gmail's POST after the person's) changes nothing. */
    public static function apply(BroadcastRecipient $recipient): void
    {
        $broadcast = $recipient->broadcast;

        if (! $broadcast) {
            return;
        }

        EmailSuppressions::add(
            (int) $broadcast->tenant_id,
            (string) $recipient->address,
            \App\Models\EmailSuppression::UNSUBSCRIBE,
            (int) $broadcast->id,
        );

        $recipient->getRelationValue('contact')?->forceFill(['broadcast_opted_out_at' => now()])->save();

        $first = BroadcastRecipient::query()
            ->whereKey($recipient->id)
            ->whereNull('unsubscribed_at')
            ->update(['unsubscribed_at' => now()]);

        if ($first > 0) {
            Broadcast::query()->whereKey($broadcast->id)->increment('unsubscribed_count');
            broadcast(new BroadcastProgress($broadcast->fresh()));
        }
    }
}
