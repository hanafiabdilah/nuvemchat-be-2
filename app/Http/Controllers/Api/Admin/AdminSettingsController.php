<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Billing\BillingRoute;
use App\Enums\Notification\NotificationType;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\AiAgentHub\AiAgentHubConfig;
use App\Services\Billing\Gateways\Direct\DirectBillingConfig;
use App\Services\Billing\PaymentService\PaymentServiceConfig;
use App\Services\Connection\Meta\FacebookConfig;
use App\Services\Connection\Meta\InstagramConfig;
use App\Services\Connection\Proxy\ApiwayConfig;
use App\Services\Connection\TikTok\TikTokConfig;
use App\Services\FeedSpark\FeedSparkConfig;
use App\Services\Notification\NotificationConfig;
use App\Services\Notification\NotificationProviderFactory;
use App\Services\VirtualNumbers\ApiwayNumbersConfig;
use App\Services\VirtualNumbers\NumberPricing;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\Youtube\YoutubeConfig;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminSettingsController extends Controller
{
    /**
     * Return platform settings. Secrets are never sent in full — only a masked
     * preview and a "set" flag so the UI can show whether a value exists.
     */
    public function show()
    {
        $token = ApiwayConfig::integratorToken();
        $partnerToken = ApiwayConfig::partnerToken();
        $paymentsKey = PaymentServiceConfig::apiKey();
        $paymentsSecret = PaymentServiceConfig::webhookSecret();

        $igSecret = InstagramConfig::clientSecret();
        $igVerify = InstagramConfig::webhookVerifyToken();
        $fbSecret = FacebookConfig::appSecret();
        $fbVerify = FacebookConfig::webhookVerifyToken();
        $ttSecret = TikTokConfig::appSecret();
        $ytSecret = YoutubeConfig::clientSecret();
        $aiToken = AiAgentHubConfig::tenantToken();
        $notifPinglyKey = NotificationConfig::pinglyApiKey();
        $notifProxyToken = NotificationConfig::proxybrToken();
        $numbersToken = ApiwayNumbersConfig::token();
        $numbersWebhookSecret = ApiwayNumbersConfig::webhookSecret();

        $apiway = [
            'base_url' => ApiwayConfig::baseUrl(),
            'integrator_token_set' => ! empty($token),
            'integrator_token_preview' => $this->mask($token),
            'partner_base_url' => ApiwayConfig::partnerBaseUrl(),
            'partner_token_set' => ! empty($partnerToken),
            'partner_token_preview' => $this->mask($partnerToken),
        ];

        return response()->json([
            'data' => [
                'apiway' => $apiway,
                // A different product on a different account: numbers are
                // bought straight from API Way, not through ProxyBR, with a
                // token generated in their portal.
                'apiway_numbers' => [
                    'base_url' => ApiwayNumbersConfig::baseUrl(),
                    'token_set' => ! empty($numbersToken),
                    'token_preview' => $this->mask($numbersToken),
                    'webhook_url' => ApiwayNumbersConfig::webhookUrl(),
                    'webhook_secret_set' => ! empty($numbersWebhookSecret),
                    'webhook_secret_preview' => $this->mask($numbersWebhookSecret),
                    // Commercial half, edited on the same tab: the markup is
                    // meaningless without the catalog cost beside it, which the
                    // test-connection call supplies.
                    'markup_pct' => NumberPricing::markupPct(),
                    'app_prices' => NumberPricing::appPrices(),
                ],
                // Prospecting: the CNPJá key that searches the CNPJ register.
                'prospecting' => [
                    'cnpja_api_key_set' => ProspectingConfig::cnpjAvailable(),
                    'cnpja_api_key_preview' => $this->mask(ProspectingConfig::cnpjaApiKey()),
                    'enabled' => ProspectingConfig::enabled(),
                    // Per business delivered, in the platform's base currency.
                    'price_cents' => ProspectingConfig::basePriceCents(),
                    // Copied from the CNPJá plan by hand: their API does not
                    // expose the quota, and CnpjaUsage measures against these.
                    'cnpja_monthly_quota' => ProspectingConfig::cnpjaMonthlyQuota(),
                    'cnpja_renewal_day' => ProspectingConfig::cnpjaRenewalDay(),
                ],
                // Feed Spark partner: the key that opens Feed Spark for each
                // person and carries their credit there, plus the recharge page
                // address the Feed Spark team needs from us (read-only).
                'feed_spark' => [
                    'base_url' => FeedSparkConfig::baseUrl(),
                    'api_key_set' => FeedSparkConfig::configured(),
                    'api_key_preview' => $this->mask(FeedSparkConfig::apiKey()),
                    'recharge_url' => FeedSparkConfig::rechargeUrl(),
                ],
                // Legacy alias kept so a Back Office build from before the API Way
                // rebrand keeps rendering this section. Drop once all clients update.
                'proxyhub' => $apiway,
                // The group's payment service. No gateway credentials live
                // here any more: which of dLocal, MercadoPago or OpenPIX takes
                // a charge is configured over there, and `provider` below only
                // asks for one.
                'payment_service' => [
                    'base_url' => PaymentServiceConfig::baseUrl(),
                    'api_key_set' => ! empty($paymentsKey),
                    'api_key_preview' => $this->mask($paymentsKey),
                    'webhook_secret_set' => ! empty($paymentsSecret),
                    'webhook_secret_preview' => $this->mask($paymentsSecret),
                    // Read-only, and the reason it is here: this is the URL an
                    // operator has to paste into the payment service's own
                    // product record. A value retyped from memory is a value
                    // typed wrong.
                    'webhook_url' => PaymentServiceConfig::webhookUrl(),
                    'provider' => PaymentServiceConfig::provider(),
                    'providers' => PaymentServiceConfig::PROVIDERS,
                ],
                // Which road takes new charges — PAYMENT_METHOD in .env, shown
                // read-only. The Back Office renders the payment-service form
                // or the two gateway forms below from this, so the screen always
                // edits the credentials that are actually in use.
                'billing_mode' => BillingRoute::current()->value,
                'billing_direct' => $this->directBillingSettings(),
                'instagram' => [
                    'client_id' => InstagramConfig::clientId(),
                    'redirect_uri' => InstagramConfig::redirectUri(),
                    'client_secret_set' => ! empty($igSecret),
                    'client_secret_preview' => $this->mask($igSecret),
                    'webhook_verify_token_set' => ! empty($igVerify),
                    'webhook_verify_token_preview' => $this->mask($igVerify),
                ],
                'facebook' => [
                    'app_id' => FacebookConfig::appId(),
                    'config_id' => FacebookConfig::configId(),
                    'messenger_config_id' => FacebookConfig::messengerConfigId(),
                    'ads_config_id' => FacebookConfig::adsConfigId(),
                    'app_secret_set' => ! empty($fbSecret),
                    'app_secret_preview' => $this->mask($fbSecret),
                    'webhook_verify_token_set' => ! empty($fbVerify),
                    'webhook_verify_token_preview' => $this->mask($fbVerify),
                ],
                'tiktok' => [
                    'app_id' => TikTokConfig::appId(),
                    'redirect_uri' => TikTokConfig::redirectUri(),
                    // Whether Connect also asks for the post & comment
                    // permissions — on only once TikTok has granted them to the
                    // app, or the consent screen breaks for the inbox too.
                    'posts_enabled' => TikTokConfig::postsEnabled(),
                    // Same rule for direct messages: on only once TikTok's
                    // data security review has granted Business Messaging.
                    'messaging_enabled' => TikTokConfig::messagingEnabled(),
                    'app_secret_set' => ! empty($ttSecret),
                    'app_secret_preview' => $this->mask($ttSecret),
                ],
                // The platform's Google OAuth client, through which every
                // workspace connects its YouTube channels. The redirect URI is
                // ours and read-only: it has to be pasted into the Google Cloud
                // console exactly, so the screen hands it over to copy.
                'youtube' => [
                    'client_id' => YoutubeConfig::clientId(),
                    'client_secret_set' => ! empty($ytSecret),
                    'client_secret_preview' => $this->mask($ytSecret),
                    'redirect_uri' => YoutubeConfig::redirectUri(),
                    'configured' => YoutubeConfig::isConfigured(),
                ],
                'ai_agent_hub' => [
                    'base_url' => AiAgentHubConfig::baseUrl(),
                    'tenant_token_set' => ! empty($aiToken),
                    'tenant_token_preview' => $this->mask($aiToken),
                    // Same value under its old, wrong name. It was never an
                    // admin token — the hub's admin API is the hub operator's,
                    // not ours. Kept so a Back Office build from before the
                    // rename keeps rendering this section.
                    'admin_token_set' => ! empty($aiToken),
                    'admin_token_preview' => $this->mask($aiToken),
                    // One hub account per workspace (X-Hub-Tenant). Off until
                    // the hub's platform endpoints are live and approved.
                    'per_workspace_accounts' => AiAgentHubConfig::perWorkspaceAccounts(),
                ],
                'notifications' => [
                    'enabled' => NotificationConfig::enabled(),
                    'provider' => NotificationConfig::provider(),
                    'providers' => app(NotificationProviderFactory::class)->available(),
                    'pingly' => [
                        'base_url' => NotificationConfig::pinglyBaseUrl(),
                        // The workspace API key plus the connection it sends
                        // through: one key serves every number, so the number
                        // is named per request.
                        'connection_id' => NotificationConfig::pinglyConnectionId(),
                        'api_key_set' => ! empty($notifPinglyKey),
                        'api_key_preview' => $this->mask($notifPinglyKey),
                    ],
                    // Labelled "API Way (Directly)" in the Back Office; the key
                    // is the channel's pre-rebrand name and stays put because
                    // it addresses live credential rows.
                    'proxybr' => [
                        'base_url' => NotificationConfig::proxybrBaseUrl(),
                        'instance_id' => NotificationConfig::proxybrInstanceId(),
                        'token_set' => ! empty($notifProxyToken),
                        'token_preview' => $this->mask($notifProxyToken),
                    ],
                    // Event catalog (label + default template + placeholders + required),
                    // current per-event toggles, and per-event message overrides.
                    'event_types' => NotificationType::catalog(),
                    'events' => NotificationConfig::eventsMap(),
                    'templates' => NotificationConfig::templatesMap(),
                    // The languages a message can be written in — the same list
                    // a market may default to. Served rather than hard-coded in
                    // the Back Office so opening a country in a new language
                    // does not leave its messages uneditable.
                    'locales' => config('markets.locales'),
                    'default_locale' => config('markets.default_locale'),
                ],
            ],
        ]);
    }

    /**
     * Update platform settings. The integrator token is only changed when a new
     * non-empty value is supplied, so saving the base URL alone won't wipe it.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            // Each key is independently optional: the channel side (core base URL +
            // integrator token) and the reseller side (partner base URL + token) are
            // edited on separate Back Office tabs, so a payload carrying only one
            // half must leave the other half alone rather than be rejected.
            'apiway' => ['sometimes', 'array'],
            'apiway.base_url' => ['sometimes', 'url', 'max:255'],
            'apiway.integrator_token' => ['nullable', 'string', 'max:255'],
            'apiway.partner_base_url' => ['nullable', 'url', 'max:255'],
            'apiway.partner_token' => ['nullable', 'string', 'max:512'],

            // Legacy payload key accepted from Back Office builds that predate the
            // API Way rebrand. Drop once all clients update.
            'proxyhub' => ['sometimes', 'array'],
            'proxyhub.base_url' => ['sometimes', 'url', 'max:255'],
            'proxyhub.integrator_token' => ['nullable', 'string', 'max:255'],
            'proxyhub.partner_base_url' => ['nullable', 'url', 'max:255'],
            'proxyhub.partner_token' => ['nullable', 'string', 'max:512'],

            'feed_spark' => ['sometimes', 'array'],
            'feed_spark.base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'feed_spark.api_key' => ['nullable', 'string', 'max:512'],
            'feed_spark.clear_api_key' => ['sometimes', 'boolean'],

            'prospecting' => ['sometimes', 'array'],
            'prospecting.cnpja_api_key' => ['nullable', 'string', 'max:512'],
            'prospecting.price_cents' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'prospecting.cnpja_monthly_quota' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'prospecting.cnpja_renewal_day' => ['sometimes', 'integer', 'min:1', 'max:28'],
            'apiway_numbers' => ['sometimes', 'array'],
            'apiway_numbers.base_url' => ['sometimes', 'url', 'max:255'],
            'apiway_numbers.token' => ['nullable', 'string', 'max:512'],
            'apiway_numbers.markup_pct' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'apiway_numbers.app_prices' => ['sometimes', 'array'],
            'apiway_numbers.app_prices.*' => ['nullable', 'integer', 'min:0', 'max:10000000'],

            'payment_service' => ['sometimes', 'array'],
            'payment_service.base_url' => ['nullable', 'url', 'max:255'],
            'payment_service.api_key' => ['nullable', 'string', 'max:512'],
            'payment_service.webhook_secret' => ['nullable', 'string', 'max:255'],
            // Empty means "let the service route", which is the default and
            // the recommendation — naming one only matters when it matters.
            'payment_service.provider' => ['nullable', 'string', Rule::in(PaymentServiceConfig::PROVIDERS)],

            // Direct billing (PAYMENT_METHOD=direct): Mercado Pago for the
            // Brazilian market, dLocal Go for every other one.
            'billing_direct' => ['sometimes', 'array'],
            'billing_direct.mercadopago' => ['sometimes', 'array'],
            'billing_direct.mercadopago.public_key' => ['nullable', 'string', 'max:255'],
            'billing_direct.mercadopago.access_token' => ['nullable', 'string', 'max:512'],
            'billing_direct.mercadopago.webhook_secret' => ['nullable', 'string', 'max:255'],
            'billing_direct.dlocalgo' => ['sometimes', 'array'],
            'billing_direct.dlocalgo.api_key' => ['nullable', 'string', 'max:512'],
            'billing_direct.dlocalgo.secret_key' => ['nullable', 'string', 'max:512'],
            'billing_direct.dlocalgo.sandbox' => ['sometimes', 'boolean'],
            'billing_direct.dlocalgo.smartfields_key' => ['nullable', 'string', 'max:255'],
            'billing_direct.stripe' => ['sometimes', 'array'],
            'billing_direct.stripe.publishable_key' => ['nullable', 'string', 'max:255', 'starts_with:pk_'],
            'billing_direct.stripe.secret_key' => ['nullable', 'string', 'max:512', 'starts_with:sk_,rk_'],
            'billing_direct.stripe.webhook_secret' => ['nullable', 'string', 'max:255', 'starts_with:whsec_'],

            'instagram' => ['sometimes', 'array'],
            'instagram.client_id' => ['nullable', 'string', 'max:255'],
            'instagram.redirect_uri' => ['nullable', 'url', 'max:255'],
            'instagram.client_secret' => ['nullable', 'string', 'max:512'],
            'instagram.webhook_verify_token' => ['nullable', 'string', 'max:255'],

            'facebook' => ['sometimes', 'array'],
            'facebook.app_id' => ['nullable', 'string', 'max:255'],
            'facebook.config_id' => ['nullable', 'string', 'max:255'],
            'facebook.messenger_config_id' => ['nullable', 'string', 'max:255'],
            'facebook.ads_config_id' => ['nullable', 'string', 'max:255'],
            'facebook.app_secret' => ['nullable', 'string', 'max:512'],
            'facebook.webhook_verify_token' => ['nullable', 'string', 'max:255'],

            'tiktok' => ['sometimes', 'array'],
            'tiktok.app_id' => ['nullable', 'string', 'max:255'],
            'tiktok.redirect_uri' => ['nullable', 'url', 'max:255'],
            'tiktok.app_secret' => ['nullable', 'string', 'max:512'],
            'tiktok.posts_enabled' => ['sometimes', 'boolean'],
            'tiktok.messaging_enabled' => ['sometimes', 'boolean'],

            'youtube' => ['sometimes', 'array'],
            'youtube.client_id' => ['nullable', 'string', 'max:255'],
            'youtube.client_secret' => ['nullable', 'string', 'max:512'],

            'ai_agent_hub' => ['sometimes', 'array'],
            'ai_agent_hub.base_url' => ['nullable', 'url', 'max:255'],
            'ai_agent_hub.tenant_token' => ['nullable', 'string', 'max:512'],
            // Old field name for the same value, still sent by Back Office
            // builds from before the rename.
            'ai_agent_hub.admin_token' => ['nullable', 'string', 'max:512'],
            'ai_agent_hub.per_workspace_accounts' => ['sometimes', 'boolean'],

            'notifications' => ['sometimes', 'array'],
            'notifications.enabled' => ['sometimes', 'boolean'],
            // Refused rather than stored: an unknown key is only discovered when
            // the factory throws inside the send job, which is to say when a
            // customer does not get their verification code.
            'notifications.provider' => ['sometimes', 'string', Rule::in(app(NotificationProviderFactory::class)->available())],
            'notifications.pingly' => ['sometimes', 'array'],
            'notifications.pingly.base_url' => ['nullable', 'url', 'max:255'],
            'notifications.pingly.api_key' => ['nullable', 'string', 'max:1024'],
            'notifications.pingly.connection_id' => ['nullable', 'string', 'max:40'],
            'notifications.proxybr' => ['sometimes', 'array'],
            'notifications.proxybr.base_url' => ['nullable', 'url', 'max:255'],
            'notifications.proxybr.instance_id' => ['nullable', 'string', 'max:255'],
            'notifications.proxybr.token' => ['nullable', 'string', 'max:1024'],
            'notifications.events' => ['sometimes', 'array'],
            'notifications.events.*' => ['boolean'],
            // Shape is checked in NotificationConfig::sanitizeTemplates rather
            // than here: an override is now per language, and a rule set that
            // only accepted the nested shape would reject a Back Office build
            // that predates languages instead of saving what it meant.
            'notifications.templates' => ['sometimes', 'array'],
        ]);

        // `proxyhub` is the pre-rebrand payload key; still honoured for older clients.
        $apiway = $validated['apiway'] ?? $validated['proxyhub'] ?? null;

        if ($apiway !== null) {
            if (array_key_exists('base_url', $apiway)) {
                Setting::set(ApiwayConfig::KEY_BASE_URL, rtrim($apiway['base_url'], '/'));
            }

            if (array_key_exists('partner_base_url', $apiway)) {
                Setting::set(
                    ApiwayConfig::KEY_PARTNER_BASE_URL,
                    $apiway['partner_base_url'] ? rtrim($apiway['partner_base_url'], '/') : null,
                );
            }

            // Secrets: only replaced when a new value is supplied.
            if (! empty($apiway['integrator_token'])) {
                Setting::set(ApiwayConfig::KEY_INTEGRATOR_TOKEN, $apiway['integrator_token']);
            }
            if (! empty($apiway['partner_token'])) {
                Setting::set(ApiwayConfig::KEY_PARTNER_TOKEN, $apiway['partner_token']);
            }
        }

        if ($request->has('feed_spark')) {
            $fs = $validated['feed_spark'];

            if (array_key_exists('base_url', $fs)) {
                // Empty = back to Feed Spark's production address.
                Setting::set(FeedSparkConfig::KEY_BASE_URL, $fs['base_url'] ? rtrim($fs['base_url'], '/') : '');
            }

            // Secret: only replaced when a new value is supplied, so saving the
            // base URL alone cannot wipe the key.
            if (! empty($fs['api_key'])) {
                Setting::set(FeedSparkConfig::KEY_API_KEY, trim((string) $fs['api_key']));
            } elseif (! empty($fs['clear_api_key'])) {
                Setting::set(FeedSparkConfig::KEY_API_KEY, '');
            }
        }

        if ($request->has('prospecting')) {
            // Secret: only replaced when a new value is supplied.
            if (! empty($validated['prospecting']['cnpja_api_key'])) {
                Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, trim((string) $validated['prospecting']['cnpja_api_key']));
            }
            if (array_key_exists('price_cents', $validated['prospecting'])) {
                Setting::set(ProspectingConfig::KEY_PRICE_CENTS, (string) (int) $validated['prospecting']['price_cents']);
            }
            if (array_key_exists('cnpja_monthly_quota', $validated['prospecting'])) {
                Setting::set(ProspectingConfig::KEY_CNPJA_MONTHLY_QUOTA, (string) (int) $validated['prospecting']['cnpja_monthly_quota']);
            }
            if (array_key_exists('cnpja_renewal_day', $validated['prospecting'])) {
                Setting::set(ProspectingConfig::KEY_CNPJA_RENEWAL_DAY, (string) (int) $validated['prospecting']['cnpja_renewal_day']);
            }
        }

        if ($request->has('apiway_numbers')) {
            $numbers = $validated['apiway_numbers'];

            if (array_key_exists('base_url', $numbers)) {
                Setting::set(ApiwayNumbersConfig::KEY_BASE_URL, rtrim($numbers['base_url'], '/'));
            }

            // Secret: only replaced when a new value is supplied, so saving the
            // markup alone cannot wipe the token that sells numbers.
            if (! empty($numbers['token'])) {
                Setting::set(ApiwayNumbersConfig::KEY_TOKEN, $numbers['token']);
            }

            NumberPricing::store($numbers);
        }

        if ($request->has('payment_service')) {
            $payments = $validated['payment_service'];

            if (array_key_exists('base_url', $payments)) {
                Setting::set(PaymentServiceConfig::KEY_BASE_URL, rtrim((string) $payments['base_url'], '/') ?: null);
            }

            // Sent explicitly, including as null: clearing it is how an
            // operator goes back to letting the service route.
            if (array_key_exists('provider', $payments)) {
                Setting::set(PaymentServiceConfig::KEY_PROVIDER, $payments['provider'] ?: null);
            }

            // Secrets: only replaced when a new value is supplied, so saving
            // the provider choice alone cannot wipe the key that takes money.
            if (! empty($payments['api_key'])) {
                Setting::set(PaymentServiceConfig::KEY_API_KEY, $payments['api_key']);
            }
            if (! empty($payments['webhook_secret'])) {
                Setting::set(PaymentServiceConfig::KEY_WEBHOOK_SECRET, $payments['webhook_secret']);
            }
        }

        if ($request->has('billing_direct')) {
            $mp = $validated['billing_direct']['mercadopago'] ?? null;

            if (is_array($mp)) {
                // Public: stored as sent, so it can also be cleared.
                if (array_key_exists('public_key', $mp)) {
                    Setting::set(DirectBillingConfig::MP_PUBLIC_KEY, trim((string) $mp['public_key']) ?: null);
                }
                // Secrets: only replaced when a new value is supplied.
                if (! empty($mp['access_token'])) {
                    Setting::set(DirectBillingConfig::MP_ACCESS_TOKEN, trim($mp['access_token']));
                }
                if (! empty($mp['webhook_secret'])) {
                    Setting::set(DirectBillingConfig::MP_WEBHOOK_SECRET, trim($mp['webhook_secret']));
                }
            }

            $go = $validated['billing_direct']['dlocalgo'] ?? null;

            if (is_array($go)) {
                if (array_key_exists('sandbox', $go)) {
                    Setting::set(DirectBillingConfig::DLOCALGO_SANDBOX, $go['sandbox'] ? '1' : '0');
                }
                if (! empty($go['api_key'])) {
                    Setting::set(DirectBillingConfig::DLOCALGO_API_KEY, trim($go['api_key']));
                }
                if (! empty($go['secret_key'])) {
                    Setting::set(DirectBillingConfig::DLOCALGO_SECRET_KEY, trim($go['secret_key']));
                }
                // Public, so saved as typed — and an empty value is meaningful:
                // it turns the card form off and leaves the hosted checkout.
                if (array_key_exists('smartfields_key', $go)) {
                    Setting::set(DirectBillingConfig::DLOCALGO_SMARTFIELDS_KEY, trim((string) $go['smartfields_key']));
                }
            }

            $stripe = $validated['billing_direct']['stripe'] ?? null;

            if (is_array($stripe)) {
                // Public, and an empty value is meaningful: without it Brazilian
                // card subscriptions go back to the Mercado Pago preapproval.
                if (array_key_exists('publishable_key', $stripe)) {
                    Setting::set(DirectBillingConfig::STRIPE_PUBLISHABLE_KEY, trim((string) $stripe['publishable_key']) ?: null);
                }
                if (! empty($stripe['secret_key'])) {
                    Setting::set(DirectBillingConfig::STRIPE_SECRET_KEY, trim($stripe['secret_key']));
                }
                if (! empty($stripe['webhook_secret'])) {
                    Setting::set(DirectBillingConfig::STRIPE_WEBHOOK_SECRET, trim($stripe['webhook_secret']));
                }
            }
        }

        if ($request->has('instagram')) {
            $ig = $validated['instagram'];

            // Public values: stored as-is.
            Setting::set(InstagramConfig::KEY_CLIENT_ID, $ig['client_id'] ?? null);
            Setting::set(InstagramConfig::KEY_REDIRECT_URI, $ig['redirect_uri'] ?? null);

            // Secrets: only replaced when a new value is supplied.
            if (! empty($ig['client_secret'])) {
                Setting::set(InstagramConfig::KEY_CLIENT_SECRET, $ig['client_secret']);
            }
            if (! empty($ig['webhook_verify_token'])) {
                Setting::set(InstagramConfig::KEY_WEBHOOK_VERIFY_TOKEN, $ig['webhook_verify_token']);
            }
        }

        if ($request->has('facebook')) {
            $fb = $validated['facebook'];

            // Public values: stored as-is.
            Setting::set(FacebookConfig::KEY_APP_ID, $fb['app_id'] ?? null);
            Setting::set(FacebookConfig::KEY_CONFIG_ID, $fb['config_id'] ?? null);
            Setting::set(FacebookConfig::KEY_MESSENGER_CONFIG_ID, $fb['messenger_config_id'] ?? null);
            // Only when sent: an older Back Office build that does not know
            // the field must not clear it by saving the Facebook tab.
            if (array_key_exists('ads_config_id', $fb)) {
                Setting::set(FacebookConfig::KEY_ADS_CONFIG_ID, $fb['ads_config_id']);
            }

            // Secrets: only replaced when a new value is supplied.
            if (! empty($fb['app_secret'])) {
                Setting::set(FacebookConfig::KEY_APP_SECRET, $fb['app_secret']);
            }
            if (! empty($fb['webhook_verify_token'])) {
                Setting::set(FacebookConfig::KEY_WEBHOOK_VERIFY_TOKEN, $fb['webhook_verify_token']);
            }
        }

        if ($request->has('tiktok')) {
            $tt = $validated['tiktok'];

            // Public values: stored as-is.
            Setting::set(TikTokConfig::KEY_APP_ID, $tt['app_id'] ?? null);
            Setting::set(TikTokConfig::KEY_REDIRECT_URI, $tt['redirect_uri'] ?? null);

            // Secret: only replaced when a new value is supplied.
            if (! empty($tt['app_secret'])) {
                Setting::set(TikTokConfig::KEY_APP_SECRET, $tt['app_secret']);
            }

            if (array_key_exists('posts_enabled', $tt)) {
                Setting::set(TikTokConfig::KEY_POSTS_ENABLED, $tt['posts_enabled'] ? '1' : null);
            }

            if (array_key_exists('messaging_enabled', $tt)) {
                Setting::set(TikTokConfig::KEY_MESSAGING_ENABLED, $tt['messaging_enabled'] ? '1' : null);
            }
        }

        if ($request->has('youtube')) {
            $yt = $validated['youtube'];

            // Public value: stored as-is (trimmed — a client id pasted with a
            // trailing space is refused by Google as a different client).
            Setting::set(YoutubeConfig::KEY_CLIENT_ID, isset($yt['client_id']) ? trim($yt['client_id']) : null);

            // Secret: only replaced when a new value is supplied.
            if (! empty($yt['client_secret'])) {
                Setting::set(YoutubeConfig::KEY_CLIENT_SECRET, trim($yt['client_secret']));
            }
        }

        if ($request->has('ai_agent_hub')) {
            $ai = $validated['ai_agent_hub'];

            // Base URL: stored as-is (falls back to the default when empty).
            Setting::set(AiAgentHubConfig::KEY_BASE_URL, $ai['base_url'] ?? null);

            // Secret: only replaced when a new value is supplied. Always
            // written under the current key, whichever field name carried it —
            // an older Back Office still calls it `admin_token`, but the value
            // has only ever been the platform's own tenant token.
            $hubToken = $ai['tenant_token'] ?? $ai['admin_token'] ?? null;

            if (! empty($hubToken)) {
                Setting::set(AiAgentHubConfig::KEY_TENANT_TOKEN, $hubToken);
            }

            // Recorded on its own: this switch decides which hub account every
            // workspace's calls run in, so when it moved has to be findable.
            if (array_key_exists('per_workspace_accounts', $ai)) {
                $before = AiAgentHubConfig::perWorkspaceAccounts();
                $after = (bool) $ai['per_workspace_accounts'];

                Setting::set(AiAgentHubConfig::KEY_PER_WORKSPACE_ACCOUNTS, $after ? '1' : '0');

                if ($before !== $after) {
                    AuditLog::record(
                        'settings.ai_hub_per_workspace_accounts',
                        $after ? 'Turned on one AI hub account per workspace' : 'Turned off one AI hub account per workspace',
                        ['before' => $before, 'after' => $after],
                    );
                }
            }
        }

        if ($request->has('notifications')) {
            $n = $validated['notifications'];

            if (array_key_exists('enabled', $n)) {
                Setting::set(NotificationConfig::KEY_ENABLED, $n['enabled'] ? '1' : '0');
            }
            if (! empty($n['provider'])) {
                Setting::set(NotificationConfig::KEY_PROVIDER, $n['provider']);
            }
            if (isset($n['pingly'])) {
                // Public values: stored as-is.
                Setting::set(NotificationConfig::KEY_PINGLY_BASE_URL, $n['pingly']['base_url'] ?? null);
                Setting::set(NotificationConfig::KEY_PINGLY_CONNECTION_ID, $n['pingly']['connection_id'] ?? null);

                // Secret: only replaced when a new value is supplied, so
                // changing the connection cannot wipe the key.
                if (! empty($n['pingly']['api_key'])) {
                    Setting::set(NotificationConfig::KEY_PINGLY_API_KEY, $n['pingly']['api_key']);
                }
            }
            if (isset($n['proxybr'])) {
                Setting::set(NotificationConfig::KEY_PROXYBR_BASE_URL, $n['proxybr']['base_url'] ?? null);
                Setting::set(NotificationConfig::KEY_PROXYBR_INSTANCE_ID, $n['proxybr']['instance_id'] ?? null);
                if (! empty($n['proxybr']['token'])) {
                    Setting::set(NotificationConfig::KEY_PROXYBR_TOKEN, $n['proxybr']['token']);
                }
            }
            if (array_key_exists('templates', $n)) {
                // Store only non-empty overrides, per language; blank falls back
                // to the packaged default for that language.
                Setting::set(
                    NotificationConfig::KEY_TEMPLATES,
                    json_encode(NotificationConfig::sanitizeTemplates($n['templates'])),
                );
            }

            if (array_key_exists('events', $n)) {
                Setting::set(NotificationConfig::KEY_EVENTS, json_encode($n['events']));
            }
        }

        AuditLog::record('settings.update', 'Updated platform settings');

        return $this->show();
    }

    /**
     * The two gateway accounts used when PAYMENT_METHOD=direct. Returned even
     * while the env says `payment_service`, so an operator can fill them in
     * before flipping it rather than after checkouts start failing.
     */
    private function directBillingSettings(): array
    {
        $mpToken = DirectBillingConfig::mpAccessToken();
        $mpSecret = DirectBillingConfig::mpWebhookSecret();
        $goKey = DirectBillingConfig::dlocalGoApiKey();
        $goSecret = DirectBillingConfig::dlocalGoSecretKey();
        $stripeKey = DirectBillingConfig::stripeSecretKey();
        $stripeSecret = DirectBillingConfig::stripeWebhookSecret();

        return [
            'mercadopago' => [
                'public_key' => DirectBillingConfig::mpPublicKey(),
                'access_token_set' => $mpToken !== null,
                'access_token_preview' => $this->mask($mpToken),
                'webhook_secret_set' => $mpSecret !== null,
                'webhook_secret_preview' => $this->mask($mpSecret),
                'webhook_url' => DirectBillingConfig::mpWebhookUrl(),
            ],
            'dlocalgo' => [
                'api_key_set' => $goKey !== null,
                'api_key_preview' => $this->mask($goKey),
                'secret_key_set' => $goSecret !== null,
                'secret_key_preview' => $this->mask($goSecret),
                'sandbox' => DirectBillingConfig::dlocalGoSandbox(),
                'smartfields_key' => DirectBillingConfig::dlocalGoSmartFieldsKey(),
                'webhook_url' => DirectBillingConfig::dlocalGoWebhookUrl(),
            ],
            'stripe' => [
                'publishable_key' => DirectBillingConfig::stripePublishableKey(),
                'secret_key_set' => $stripeKey !== null,
                'secret_key_preview' => $this->mask($stripeKey),
                'webhook_secret_set' => $stripeSecret !== null,
                'webhook_secret_preview' => $this->mask($stripeSecret),
                'webhook_url' => DirectBillingConfig::stripeWebhookUrl(),
                // Both keys stored = Brazilian card subscriptions go to Stripe.
                'active' => $stripeKey !== null && DirectBillingConfig::stripePublishableKey() !== null,
            ],
        ];
    }

    private function mask(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        $len = strlen($value);

        return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', max(4, $len - 4)).substr($value, -4);
    }
}
