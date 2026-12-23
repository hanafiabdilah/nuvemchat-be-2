<?php

namespace App\Services\Email\Ses;

use Aws\Exception\AwsException;
use Symfony\Component\Mime\Email;

/**
 * Hands one finished campaign e-mail to Amazon SES.
 *
 * The rate and quota checks live here, not in the campaign pump, because they
 * are the account's limits and the account is shared by every workspace: two
 * campaigns from two customers running at once have to fit together inside
 * one per-second rate.
 *
 * SES refusals are sorted into two kinds. Those about the account (throttled,
 * daily quota, sending paused, identity gone) stop the campaign — the next
 * recipient would be refused for the same reason — and are thrown as
 * CampaignHalt. Those about this one message (MessageRejected) fail only this
 * recipient.
 */
class SesMailer
{
    public function __construct(
        private SesGateway $gateway,
        private SesAccountState $account,
    ) {}

    public function send(string $from, string $to, Email $email, CampaignEmail $campaign): string
    {
        if ($this->account->dailyQuotaExhausted()) {
            throw CampaignHalt::dailyQuota();
        }

        $this->account->waitForSlot();

        try {
            return $this->gateway->sendRaw($from, $to, $email->toString(), $campaign->tags());
        } catch (AwsException $e) {
            throw $this->halt($e) ?? $e;
        }
    }

    private function halt(AwsException $e): ?CampaignHalt
    {
        $code = (string) $e->getAwsErrorCode();
        $message = strtolower((string) $e->getAwsErrorMessage());

        return match (true) {
            str_contains($message, 'daily message quota') => CampaignHalt::dailyQuota(),
            in_array($code, ['TooManyRequestsException', 'Throttling', 'ThrottlingException'], true) => CampaignHalt::busy(),
            in_array($code, ['AccountSuspendedException', 'SendingPausedException'], true) => new CampaignHalt('E-mail sending through Pingly is unavailable right now. Our team has been alerted.'),
            in_array($code, ['MailFromDomainNotVerifiedException', 'NotFoundException'], true),
            $code === 'MessageRejected' && str_contains($message, 'not verified') => CampaignHalt::routeUnavailable(),
            default => null,
        };
    }
}
