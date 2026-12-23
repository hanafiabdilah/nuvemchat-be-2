<?php

namespace App\Enums\Billing;

/**
 * Canonical numeric quota keys. Absent or null always means unlimited.
 *
 * Same contract as Feature: this enum is the list, the Back Office plan editor
 * renders whatever is here, and AdminPlanController refuses anything else. A
 * quota nobody enforces is worse than no quota — it gets sold and then silently
 * ignored — so `enforced()` states, per key, where the check actually lives.
 */
enum Quota: string
{
    /**
     * Connections are capped in two kinds, never as one total: WhatsApp
     * (Official — Coexistence and migrated numbers included — and API Way) and
     * everything else. WhatsApp is the channel customers buy the product for,
     * so a plan sells it apart from Instagram, e-mail or the website chat.
     * Which kind a channel is decides `Channel::connectionQuota()`.
     *
     * Both replaced `max_connections` (migration 2026_10_28_000100, which gave
     * every stored plan, snapshot and override both limits at the old value).
     */
    case MaxWhatsappConnections = 'max_whatsapp_connections';
    case MaxOtherConnections = 'max_other_connections';
    case MaxAgents = 'max_agents';
    case IncludedTrainedAgents = 'included_trained_agents';

    // `included_instances` (API Way) was removed in Nov 2026: instances are
    // free and capped only by `max_whatsapp_connections` — a connection gets
    // its instance when it connects. See migration 2026_11_12_000100.

    /**
     * Gallery storage the plan includes, in whole gigabytes.
     *
     * ⚠️ Like `included_trained_agents` and unlike everything above it, an
     * absent value means ZERO, not unlimited. Stored bytes are the one cost
     * that only ever rises and never stops being paid, so reading silence as
     * "unlimited" would hand every plan that predates this feature an open
     * tab on the platform's disk. A plan that has not said how much storage
     * it includes has not included any — and the tenant can still rent.
     */
    case GalleryStorageGb = 'gallery_storage_gb';

    /**
     * E-mails a month the plan includes on campaigns sent through Amazon SES.
     *
     * ⚠️ Absent means ZERO, not unlimited — same reading as the two above.
     * Every one of these e-mails is paid to AWS by the platform; a plan that
     * has not said how many it includes has not included any. Past the
     * allowance the workspace still sends, paid from the prepaid balance in
     * blocks (CampaignEmailBilling).
     */
    case IncludedCampaignEmails = 'included_campaign_emails';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $q) => $q->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::MaxWhatsappConnections => 'WhatsApp connections',
            self::MaxOtherConnections => 'Other connections',
            self::MaxAgents => 'Agents',
            self::IncludedTrainedAgents => 'Included trained agents',
            self::GalleryStorageGb => 'Gallery storage (GB)',
            self::IncludedCampaignEmails => 'Campaign e-mails per month',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::MaxWhatsappConnections => 'WhatsApp numbers the workspace may connect at once, WhatsApp Official and API Way together.',
            self::MaxOtherConnections => 'Every other channel the workspace may connect at once: Instagram, Messenger, Telegram, TikTok, Discord, e-mail and the website chat.',
            self::MaxAgents => 'User seats in the workspace.',
            self::IncludedTrainedAgents => 'Pre-trained catalog agents the plan may hire at no extra cost.',
            self::GalleryStorageGb => 'Media library space included with the plan. Absent or 0 means none — the tenant can still rent space per GB.',
            self::IncludedCampaignEmails => 'E-mails sent through Amazon SES the plan includes each month, free. Absent or 0 means none — the workspace pays from its balance, per block of 1,000.',
        };
    }

    /** Where the limit is actually applied, for the editor to show honestly. */
    public function enforcedAt(): string
    {
        return match ($this) {
            self::MaxWhatsappConnections => 'On creating or duplicating a WhatsApp connection.',
            self::MaxOtherConnections => 'On creating or duplicating any other connection.',
            self::MaxAgents => 'On inviting a new agent.',
            self::IncludedTrainedAgents => 'On hiring from the catalog; past the limit the agent is a one-off purchase.',
            self::GalleryStorageGb => 'On uploading to the gallery. Over the limit the library goes read-only — nothing is ever deleted.',
            self::IncludedCampaignEmails => 'On each campaign e-mail sent through Amazon SES. Past the allowance it is charged to the balance; with no balance the campaign pauses.',
        };
    }
}
