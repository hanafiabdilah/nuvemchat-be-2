<?php

namespace App\Services\Email\Ses;

use App\Models\Setting;

/**
 * The platform's Amazon SES account, kept in the `settings` table like every
 * other platform credential and edited in Back Office → Integrations →
 * Amazon SES.
 *
 * One account for every workspace: SES is a platform service here, not
 * something a customer connects. That is what lets a business with no AWS
 * account send a campaign — and it is also why a single workspace with a
 * dirty list is a risk to everyone else (see SesReputationGuard).
 */
class SesConfig
{
    public const KEY_ACCESS_KEY_ID = 'ses.access_key_id';

    public const KEY_SECRET_ACCESS_KEY = 'ses.secret_access_key';

    public const KEY_REGION = 'ses.region';

    public const KEY_ENABLED = 'ses.enabled';

    public const KEY_CONFIGURATION_SET = 'ses.configuration_set';

    /** Written by the "Set up events" action, never typed. */
    public const KEY_SNS_TOPIC_ARN = 'ses.sns_topic_arn';

    /** São Paulo: the same region as the platform's servers. */
    public const DEFAULT_REGION = 'sa-east-1';

    public const DEFAULT_CONFIGURATION_SET = 'pingly-campaigns';

    public const DEFAULT_TOPIC_NAME = 'pingly-ses-events';

    public static function accessKeyId(): ?string
    {
        return Setting::get(self::KEY_ACCESS_KEY_ID) ?: null;
    }

    public static function secretAccessKey(): ?string
    {
        return Setting::get(self::KEY_SECRET_ACCESS_KEY) ?: null;
    }

    public static function region(): string
    {
        return Setting::get(self::KEY_REGION) ?: self::DEFAULT_REGION;
    }

    public static function configurationSet(): string
    {
        return Setting::get(self::KEY_CONFIGURATION_SET) ?: self::DEFAULT_CONFIGURATION_SET;
    }

    public static function snsTopicArn(): ?string
    {
        return Setting::get(self::KEY_SNS_TOPIC_ARN) ?: null;
    }

    /**
     * The switch an operator flips once the account is out of the SES
     * sandbox. Off, every campaign keeps going through the mailbox's own SMTP
     * — which is how the platform behaved before this integration existed.
     */
    public static function enabled(): bool
    {
        return in_array(Setting::get(self::KEY_ENABLED), ['1', 'true'], true);
    }

    public static function hasCredentials(): bool
    {
        return self::accessKeyId() !== null && self::secretAccessKey() !== null;
    }

    /** Credentials present and the switch on: campaigns may route here. */
    public static function isActive(): bool
    {
        return self::enabled() && self::hasCredentials();
    }
}
