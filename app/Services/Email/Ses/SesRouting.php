<?php

namespace App\Services\Email\Ses;

use App\Enums\Connection\Channel;
use App\Models\Connection;
use App\Models\EmailSendingDomain;

/**
 * Which road a campaign from this e-mail connection takes.
 *
 * Amazon SES when the platform account is active and the mailbox's address is
 * on a domain this workspace has verified (or a subdomain of one — SES lets a
 * verified domain send from its subdomains).
 *
 * ⚠️ That is the ONLY road a campaign may take (decision, Dec 2026): a mailbox
 * whose address is not on a verified domain — gmail.com, outlook.com, or a
 * company domain nobody verified yet — cannot send campaigns at all. Its SMTP
 * is for the conversations in Webmail, one e-mail at a time; bulk mail through
 * it has no bounce or spam-report handling and no statistics, and is how a
 * customer's own mailbox gets blocked by its provider. `campaignProblem()` is
 * the one sentence every entry point refuses with.
 */
class SesRouting
{
    public const SES = 'ses';

    public const SMTP = 'smtp';

    public static function routeFor(Connection $connection): string
    {
        return self::domainFor($connection) !== null ? self::SES : self::SMTP;
    }

    /**
     * Why a campaign cannot be sent from this mailbox, or null when it can.
     * Read by the controller (create, edit, CRM bulk e-mail), by start() (send
     * now, resume, the scheduler) and by the pump before every batch.
     */
    public static function campaignProblem(Connection $connection): ?string
    {
        if ($connection->channel !== Channel::Email) {
            return null;
        }

        if (! SesConfig::isActive()) {
            return 'E-mail campaigns are not available yet.';
        }

        if (self::domainFor($connection) === null) {
            return 'E-mail campaigns are only sent from an address on a verified domain. Verify the domain of this mailbox in Settings → Sender domains.';
        }

        return null;
    }

    public static function domainFor(Connection $connection): ?EmailSendingDomain
    {
        if ($connection->channel !== Channel::Email || ! SesConfig::isActive()) {
            return null;
        }

        $address = self::addressOf($connection);

        if ($address === null) {
            return null;
        }

        $domain = strtolower(substr($address, strrpos($address, '@') + 1));
        $candidates = [];
        $parts = explode('.', $domain);

        while (count($parts) >= 2) {
            $candidates[] = implode('.', $parts);
            array_shift($parts);
        }

        return EmailSendingDomain::query()
            ->where('tenant_id', $connection->tenant_id)
            ->whereIn('domain', $candidates)
            ->where('status', EmailSendingDomain::STATUS_VERIFIED)
            ->orderByRaw('LENGTH(domain) DESC')
            ->first();
    }

    public static function addressOf(Connection $connection): ?string
    {
        $email = strtolower(trim((string) ($connection->credentials['email'] ?? '')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
