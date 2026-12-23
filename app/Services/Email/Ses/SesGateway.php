<?php

namespace App\Services\Email\Ses;

use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\SesV2\SesV2Client;
use Aws\Sns\SnsClient;

/**
 * Every call the platform makes to Amazon SES (and the one SNS topic that
 * carries SES's events back), in one place.
 *
 * Bound in the container so tests swap in a fake; nothing else in the app
 * talks to the AWS SDK. Errors are left as AwsException — the callers decide
 * what a refusal means for the person in front of them, and the operator's
 * test button wants the AWS wording verbatim.
 */
class SesGateway
{
    private ?SesV2Client $ses = null;

    private ?SnsClient $sns = null;

    /**
     * The account's sending state: whether it may send at all, whether it is
     * still in the sandbox, and the quota.
     *
     * @return array{sending_enabled: bool, production_access: bool, enforcement_status: ?string, max_24_hour_send: float, max_send_rate: float, sent_last_24_hours: float}
     */
    public function account(): array
    {
        $result = $this->ses()->getAccount();
        $quota = $result['SendQuota'] ?? [];

        return [
            'sending_enabled' => (bool) ($result['SendingEnabled'] ?? false),
            'production_access' => (bool) ($result['ProductionAccessEnabled'] ?? false),
            'enforcement_status' => $result['EnforcementStatus'] ?? null,
            'max_24_hour_send' => (float) ($quota['Max24HourSend'] ?? 0),
            'max_send_rate' => (float) ($quota['MaxSendRate'] ?? 0),
            'sent_last_24_hours' => (float) ($quota['SentLast24Hours'] ?? 0),
        ];
    }

    /**
     * Register a domain with Easy DKIM. Returns the three DKIM tokens the
     * customer has to publish as CNAMEs.
     *
     * @return array{tokens: list<string>, status: string}
     */
    public function createDomainIdentity(string $domain): array
    {
        $result = $this->ses()->createEmailIdentity([
            'EmailIdentity' => $domain,
            'ConfigurationSetName' => SesConfig::configurationSet(),
        ]);

        return [
            'tokens' => array_values($result['DkimAttributes']['Tokens'] ?? []),
            'status' => $this->identityStatus($result['DkimAttributes']['Status'] ?? null, (bool) ($result['VerifiedForSendingStatus'] ?? false)),
        ];
    }

    /**
     * @return array{tokens: list<string>, status: string}|null  null when SES does not know the domain
     */
    public function domainIdentity(string $domain): ?array
    {
        try {
            $result = $this->ses()->getEmailIdentity(['EmailIdentity' => $domain]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() === 'NotFoundException') {
                return null;
            }

            throw $e;
        }

        return [
            'tokens' => array_values($result['DkimAttributes']['Tokens'] ?? []),
            'status' => $this->identityStatus($result['DkimAttributes']['Status'] ?? null, (bool) ($result['VerifiedForSendingStatus'] ?? false)),
        ];
    }

    public function deleteDomainIdentity(string $domain): void
    {
        try {
            $this->ses()->deleteEmailIdentity(['EmailIdentity' => $domain]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') {
                throw $e;
            }
        }
    }

    /**
     * Send one MIME message. Returns SES's message id — the key every event
     * about this e-mail comes back with.
     *
     * @param  array<string, string>  $tags
     */
    public function sendRaw(string $from, string $to, string $raw, array $tags = []): string
    {
        $result = $this->ses()->sendEmail([
            'FromEmailAddress' => $from,
            'Destination' => ['ToAddresses' => [$to]],
            'Content' => ['Raw' => ['Data' => $raw]],
            'ConfigurationSetName' => SesConfig::configurationSet(),
            'EmailTags' => array_map(
                fn (string $name, string $value) => ['Name' => $name, 'Value' => $value],
                array_keys($tags),
                array_values($tags),
            ),
        ]);

        return (string) $result['MessageId'];
    }

    /**
     * Create (or find) everything events need: the SNS topic, our HTTPS
     * subscription to it, the configuration set with open/click tracking, and
     * the event destination that publishes to the topic. Idempotent — an
     * operator can press it again after changing anything.
     *
     * The topic is created first and returned separately (createTopic()) so
     * the caller can store its ARN before subscribing: SNS posts the
     * subscription confirmation within a second, and the webhook only accepts
     * messages from the stored topic.
     */
    public function createTopic(): string
    {
        return (string) $this->sns()->createTopic(['Name' => SesConfig::DEFAULT_TOPIC_NAME])['TopicArn'];
    }

    public function setUpEvents(string $endpoint, string $topicArn): void
    {
        $this->sns()->subscribe([
            'TopicArn' => $topicArn,
            'Protocol' => 'https',
            'Endpoint' => $endpoint,
            'ReturnSubscriptionArn' => true,
        ]);

        $set = SesConfig::configurationSet();

        try {
            $this->ses()->createConfigurationSet([
                'ConfigurationSetName' => $set,
                'SendingOptions' => ['SendingEnabled' => true],
                'ReputationOptions' => ['ReputationMetricsEnabled' => true],
                'SuppressionOptions' => ['SuppressedReasons' => ['BOUNCE', 'COMPLAINT']],
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $e;
            }
        }

        $destination = [
            'Enabled' => true,
            'MatchingEventTypes' => ['SEND', 'REJECT', 'BOUNCE', 'COMPLAINT', 'DELIVERY', 'OPEN', 'CLICK', 'RENDERING_FAILURE', 'DELIVERY_DELAY'],
            'SnsDestination' => ['TopicArn' => $topicArn],
        ];

        try {
            $this->ses()->createConfigurationSetEventDestination([
                'ConfigurationSetName' => $set,
                'EventDestinationName' => 'pingly-sns',
                'EventDestination' => $destination,
            ]);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                throw $e;
            }

            $this->ses()->updateConfigurationSetEventDestination([
                'ConfigurationSetName' => $set,
                'EventDestinationName' => 'pingly-sns',
                'EventDestination' => $destination,
            ]);
        }

        // Bounces and complaints are suppressed account-wide as well: our own
        // list skips them before a send is paid for, SES's catches whatever
        // reaches it anyway.
        $this->ses()->putAccountSuppressionAttributes(['SuppressedReasons' => ['BOUNCE', 'COMPLAINT']]);
    }

    /** SES's two DKIM/verification fields read as one status. */
    private function identityStatus(?string $dkim, bool $verifiedForSending): string
    {
        if ($verifiedForSending || $dkim === 'SUCCESS') {
            return 'verified';
        }

        return match ($dkim) {
            'FAILED' => 'failed',
            'TEMPORARY_FAILURE' => 'temporary_failure',
            default => 'pending',
        };
    }

    private function ses(): SesV2Client
    {
        return $this->ses ??= new SesV2Client([
            'version' => 'latest',
            'region' => SesConfig::region(),
            'credentials' => $this->credentials(),
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
        ]);
    }

    private function sns(): SnsClient
    {
        return $this->sns ??= new SnsClient([
            'version' => 'latest',
            'region' => SesConfig::region(),
            'credentials' => $this->credentials(),
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
        ]);
    }

    private function credentials(): Credentials
    {
        if (! SesConfig::hasCredentials()) {
            throw new \RuntimeException('Amazon SES is not configured.');
        }

        return new Credentials((string) SesConfig::accessKeyId(), (string) SesConfig::secretAccessKey());
    }
}
