<?php

namespace Tests\Support;

use App\Models\EmailSendingDomain;
use App\Models\Setting;
use App\Services\Email\Ses\CampaignEmail;
use App\Services\Email\Ses\SesConfig;
use App\Services\Email\Ses\SesMailer;
use Symfony\Component\Mime\Email;

/**
 * E-mail campaigns only go out through Amazon SES, from a verified domain.
 * Tests about what a campaign e-mail contains use these to open that road
 * without reaching AWS.
 */
class SesFixtures
{
    public static function enable(): void
    {
        Setting::set(SesConfig::KEY_ACCESS_KEY_ID, 'AKIATEST');
        Setting::set(SesConfig::KEY_SECRET_ACCESS_KEY, 'secret');
        Setting::set(SesConfig::KEY_ENABLED, '1');
        Setting::set(SesConfig::KEY_SNS_TOPIC_ARN, 'arn:aws:sns:sa-east-1:123:pingly-ses-events');
    }

    public static function verify(int $tenantId, string $domain): EmailSendingDomain
    {
        return EmailSendingDomain::create([
            'tenant_id' => $tenantId,
            'domain' => $domain,
            'status' => EmailSendingDomain::STATUS_VERIFIED,
            'dkim_tokens' => ['tok1', 'tok2', 'tok3'],
            'verified_at' => now(),
        ]);
    }

    /** SES enabled and `$domain` verified for the workspace, in one call. */
    public static function ready(int $tenantId, string $domain = 'example.com'): void
    {
        self::enable();
        self::verify($tenantId, $domain);
    }

    /**
     * Stands in for SES and keeps every campaign e-mail handed to it, as the
     * Symfony message, in `->messages`.
     */
    public static function mailer(): SesMailer
    {
        $mailer = new class extends SesMailer
        {
            /** @var list<Email> */
            public array $messages = [];

            public function __construct() {}

            public function send(string $from, string $to, Email $email, CampaignEmail $campaign): string
            {
                $this->messages[] = $email;

                return 'ses-test-'.count($this->messages);
            }
        };

        app()->instance(SesMailer::class, $mailer);

        return $mailer;
    }
}
