<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EmailSendingDomain;
use App\Models\Setting;
use App\Models\Tenant;
use App\Services\Email\Ses\CampaignEmailPricing;
use App\Services\Email\Ses\SesAccountState;
use App\Services\Email\Ses\SesConfig;
use App\Services\Email\Ses\SesGateway;
use App\Services\Email\Ses\SesReputationGuard;
use App\Services\Money\ExchangeRates;
use App\Services\Money\MarketMoney;
use Aws\Exception\AwsException;
use Illuminate\Http\Request;

/**
 * Back Office → Integrations → Amazon SES: the platform account campaign
 * e-mails go out through, what they are sold for, and the workspaces paused
 * for their bounce or complaint rate.
 */
class AdminSesController extends Controller
{
    public function show()
    {
        return response()->json(['data' => $this->summary()]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'access_key_id' => ['nullable', 'string', 'max:128'],
            'secret_access_key' => ['nullable', 'string', 'max:256'],
            'region' => ['sometimes', 'string', 'regex:/^[a-z]{2}-[a-z]+-\d$/'],
            'configuration_set' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'enabled' => ['sometimes', 'boolean'],
            'cost_usd_per_1000' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'attachment_cost_usd_per_gb' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
        ]);

        // Secrets only replaced when a new value is typed: saving the markup
        // alone must not wipe the key that sends every campaign.
        if (! empty($data['access_key_id'])) {
            Setting::set(SesConfig::KEY_ACCESS_KEY_ID, trim($data['access_key_id']));
        }
        if (! empty($data['secret_access_key'])) {
            Setting::set(SesConfig::KEY_SECRET_ACCESS_KEY, trim($data['secret_access_key']));
        }
        if (array_key_exists('region', $data)) {
            Setting::set(SesConfig::KEY_REGION, $data['region']);
        }
        if (array_key_exists('configuration_set', $data)) {
            Setting::set(SesConfig::KEY_CONFIGURATION_SET, $data['configuration_set']);
        }
        if (array_key_exists('enabled', $data)) {
            Setting::set(SesConfig::KEY_ENABLED, $data['enabled'] ? '1' : '0');
        }

        CampaignEmailPricing::store($data);

        AuditLog::record('ses.settings_updated', 'Updated the Amazon SES settings', array_intersect_key($data, array_flip([
            'region', 'configuration_set', 'enabled', 'cost_usd_per_1000', 'attachment_cost_usd_per_gb', 'markup_pct',
        ])) + [
            'access_key_changed' => ! empty($data['access_key_id']),
            'secret_changed' => ! empty($data['secret_access_key']),
        ]);

        return response()->json(['data' => $this->summary()]);
    }

    /** The account as SES sees it — verbatim, for the operator. */
    public function test(SesAccountState $state)
    {
        if (! SesConfig::hasCredentials()) {
            return response()->json(['message' => 'Save the access key and secret first.'], 422);
        }

        try {
            $account = app(SesGateway::class)->account();
        } catch (AwsException $e) {
            return response()->json([
                'message' => $e->getAwsErrorCode().': '.$e->getAwsErrorMessage(),
            ], 502);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $state->get(fresh: true);

        return response()->json(['data' => $account]);
    }

    /** SNS topic + subscription + configuration set + event destination. */
    public function setUpEvents(Request $request)
    {
        if (! SesConfig::hasCredentials()) {
            return response()->json(['message' => 'Save the access key and secret first.'], 422);
        }

        $endpoint = route('webhook.ses');

        try {
            $gateway = app(SesGateway::class);
            $topicArn = $gateway->createTopic();
            // Stored before subscribing: the confirmation SNS posts right away
            // is only accepted from the stored topic.
            Setting::set(SesConfig::KEY_SNS_TOPIC_ARN, $topicArn);
            $gateway->setUpEvents($endpoint, $topicArn);
        } catch (AwsException $e) {
            return response()->json([
                'message' => $e->getAwsErrorCode().': '.$e->getAwsErrorMessage(),
            ], 502);
        }

        AuditLog::record('ses.events_set_up', 'Set up Amazon SES event publishing', [
            'topic_arn' => $topicArn,
            'endpoint' => $endpoint,
        ]);

        return response()->json(['data' => $this->summary()]);
    }

    public function liftPause(Request $request, Tenant $tenant)
    {
        $reason = $tenant->email_sending_paused_reason;
        SesReputationGuard::lift($tenant);

        AuditLog::record('ses.workspace_unpaused', "Lifted the e-mail sending pause of workspace #{$tenant->id}", [
            'tenant_id' => $tenant->id,
            'reason' => $reason,
        ]);

        return response()->json(['data' => $this->summary()]);
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $baseCurrency = MarketMoney::baseCurrency();

        return [
            'access_key_id_set' => SesConfig::accessKeyId() !== null,
            'access_key_id_preview' => $this->mask(SesConfig::accessKeyId()),
            'secret_access_key_set' => SesConfig::secretAccessKey() !== null,
            'region' => SesConfig::region(),
            'configuration_set' => SesConfig::configurationSet(),
            'enabled' => SesConfig::enabled(),
            'sns_topic_arn' => SesConfig::snsTopicArn(),
            // Read-only: the address SNS posts to.
            'webhook_url' => route('webhook.ses'),
            'pricing' => CampaignEmailPricing::settings() + [
                'currency' => $baseCurrency,
                'block_price_cents' => CampaignEmailPricing::blockPriceCents($baseCurrency),
                'data_block_price_cents' => CampaignEmailPricing::dataBlockPriceCents($baseCurrency),
                'usd_rate' => ExchangeRates::perUsd($baseCurrency),
            ],
            'domains' => [
                'total' => EmailSendingDomain::query()->count(),
                'verified' => EmailSendingDomain::query()->where('status', EmailSendingDomain::STATUS_VERIFIED)->count(),
            ],
            'paused_workspaces' => Tenant::query()
                ->whereNotNull('email_sending_paused_at')
                ->with('user:id,name,email')
                ->orderByDesc('email_sending_paused_at')
                ->limit(100)
                ->get()
                ->map(fn (Tenant $tenant) => [
                    'id' => $tenant->id,
                    'name' => $tenant->user?->name,
                    'email' => $tenant->user?->email,
                    'paused_at' => $tenant->email_sending_paused_at?->toIso8601String(),
                    'reason' => $tenant->email_sending_paused_reason,
                    'stats' => SesReputationGuard::stats($tenant->id),
                ])
                ->values(),
        ];
    }

    private function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('•', 4).substr($value, -4);
    }
}
