<?php

namespace App\Services\Email\Ses;

/**
 * Thrown while sending a campaign e-mail when the problem is the campaign's,
 * not the recipient's: no balance for the next block, SES's daily quota, the
 * workspace paused for its bounce rate. The recipient goes back to the pool
 * untouched; the pump either pauses the campaign (`pause`) or comes back later.
 */
class CampaignHalt extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly bool $pause = true,
        public readonly int $retryAfterSeconds = 900,
    ) {
        parent::__construct($reason);
    }

    public static function insufficientCredit(): self
    {
        return new self('Not enough balance to buy the next block of campaign e-mails — add balance and resume the campaign.');
    }

    public static function priceUnavailable(): self
    {
        return new self('Campaign e-mails are not priced in this workspace\'s currency yet.');
    }

    public static function workspacePaused(?string $reason): self
    {
        return new self('E-mail sending is paused for this workspace: '.($reason ?: 'too many bounces or spam complaints').'.');
    }

    public static function routeUnavailable(): self
    {
        return new self('E-mail campaigns are only sent from an address on a verified domain. Verify the domain of this mailbox in Settings → Sender domains.');
    }

    public static function dailyQuota(): self
    {
        return new self('The platform\'s daily e-mail limit has been reached — the campaign continues automatically later.', pause: false, retryAfterSeconds: 1800);
    }

    public static function busy(): self
    {
        return new self('Sending is at its rate limit.', pause: false, retryAfterSeconds: 5);
    }
}
