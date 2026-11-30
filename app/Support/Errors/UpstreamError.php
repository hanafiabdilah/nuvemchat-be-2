<?php

namespace App\Support\Errors;

use App\Exceptions\UpstreamServiceException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single place an outside system's words are turned into ours.
 *
 * Every integration this platform talks to answers failures in its own dialect,
 * written for whoever maintains *it*: "provider must be one of the following
 * values: OPENAI, ANTHROPIC", "(#131047) Re-engagement message", "node_error /
 * not connected", "platform_capacity_reached". Those strings used to travel
 * unchanged into a toast in front of a business owner, and every one of them
 * fails the same way — it names a system the customer does not have, in a
 * vocabulary they cannot act on, for a problem that is usually ours.
 *
 * So the raw text stops here. It is logged, with a short reference the customer
 * can quote back, and what leaves is copy about the thing the customer actually
 * bought: their connection, their agent, their campaign.
 *
 * Two rules the dictionaries below are built on:
 *
 *  - Only translate into something *actionable*. "A janela de 24 horas expirou,
 *    use um template" earns its specificity; inventing a confident-sounding
 *    cause for a failure we have never seen is worse than admitting we do not
 *    know, so unrecognised failures get the vague copy plus the reference.
 *  - Never blame the customer for our plumbing. Missing platform credentials,
 *    a hub that rejects a field we sent, a partner token that expired: those
 *    read as "estamos com um problema", never as "verifique seus dados".
 */
final class UpstreamError
{
    /**
     * Translate and log; hand back an exception ready to throw.
     *
     * @param  string|null  $raw  The upstream's own words. Logged, never shown.
     * @param  string|null  $upstreamCode  Their error code, when they send one.
     * @param  array<string, mixed>  $context  Extra fields for the log line.
     */
    public static function exception(
        UpstreamProvider $provider,
        ?string $raw,
        ?string $upstreamCode = null,
        int $status = 502,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ): UpstreamServiceException {
        [$code, $message, $httpStatus] = self::resolve($provider, $raw, $upstreamCode, $status);
        $ref = self::log($provider, $raw, $upstreamCode, $status, $code, $context);

        return new UpstreamServiceException(
            provider: $provider,
            userMessage: $message,
            errorCode: $code,
            httpStatus: $httpStatus,
            reference: $ref,
            rawMessage: $raw,
            previous: $previous,
            details: $details,
        );
    }

    /**
     * Same translation, as a response — for the controllers that return rather
     * than throw.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extra  Fields the caller needs alongside
     *                                       the message (balances, caps): payload, never prose.
     */
    public static function response(
        UpstreamProvider $provider,
        ?string $raw,
        ?string $upstreamCode = null,
        int $status = 502,
        array $context = [],
        array $extra = [],
    ): JsonResponse {
        return self::exception($provider, $raw, $upstreamCode, $status, $context)->toResponse($extra);
    }

    /**
     * The safe sentence for a caught exception, keeping ours when it is ours.
     *
     * The catch blocks that use this sit at the bottom of long call stacks and
     * see everything: a Graph refusal, a Guzzle timeout, and — the case this
     * method exists for — a hint we already wrote for exactly this failure.
     * Translating that hint would be a silent downgrade, and the only place it
     * would show up is a customer who was told less than we knew.
     *
     * @param  array<string, mixed>  $context
     */
    public static function messageFrom(
        UpstreamProvider $provider,
        \Throwable $th,
        array $context = [],
    ): string {
        if ($th instanceof HasUserSafeMessage) {
            return $th->getMessage();
        }

        return self::message(
            $provider,
            $th->getMessage(),
            status: 502,
            context: array_merge($context, ['exception' => $th::class]),
        );
    }

    /**
     * Just the safe sentence, for the places that store a string instead of
     * answering a request — a failed campaign row, a job's status field.
     *
     * @param  array<string, mixed>  $context
     */
    public static function message(
        UpstreamProvider $provider,
        ?string $raw,
        ?string $upstreamCode = null,
        int $status = 502,
        array $context = [],
    ): string {
        return self::exception($provider, $raw, $upstreamCode, $status, $context)->getMessage();
    }

    /**
     * Whether a string looks like it came from outside.
     *
     * Used by the safety net (SanitizeUpstreamErrors) to catch leaks from call
     * sites nobody has converted yet, and only ever on error responses. It is
     * deliberately a short list of high-signal fingerprints: a heuristic that
     * over-fires would rewrite our own copy, which is a worse failure than the
     * one it is guarding against.
     */
    public static function looksExternal(string $text): bool
    {
        $probe = Str::lower($text);

        foreach (self::FINGERPRINTS as $needle) {
            if (str_contains($probe, $needle)) {
                return true;
            }
        }

        // "(#131047)" and friends — Meta's error codes, which only ever appear
        // inside Graph's own message strings.
        return (bool) preg_match('/\(#\d{2,6}\)/', $probe);
    }

    /**
     * Substrings that no sentence we wrote would ever contain: upstream host
     * names, vendor error vocabulary, transport-level noise and stack traces.
     */
    private const FINGERPRINTS = [
        // Hosts we call.
        'api-ia.ipbr.pro',
        'whats-api.ipbr.pro',
        'portal.apiway.com.br',
        'graph.facebook.com',
        'api.telegram.org',
        'discord.com/api',
        'gateway.proxybr.com.br',
        'api.elevenlabs.io',
        'api.openai.com',
        'business-api.tiktok.com',
        'tiktokcdn.com',
        'googleapis.com',
        'accounts.google.com',
        'api.openpix.com.br',
        'api.woovi-sandbox.com',
        'api.mercadopago.com',
        'api.asaas.com',
        'api-sandbox.asaas.com',
        'api.stripe.com',
        'api.xpag.global',
        'api.spedy.com.br',
        'sandbox-api.spedy.com.br',
        'google-analytics.com',
        // Vendor vocabulary.
        'oauthexception',
        'fbtrace_id',
        'must be one of the following values',
        'should not exist',
        'should not be empty',
        'must be a string',
        'must be an object',
        'node_error',
        // The payment service names the gateway that refused; that sentence is
        // for whoever operates it, never for the person who pressed Pay.
        'provider account ',
        'access_token',
        'invalid_grant',
        'invalid_client',
        // Transport / runtime noise.
        'curl error',
        'client error:',
        'server error:',
        'sqlstate',
        'stack trace',
        '/var/www/',
        'guzzlehttp',
    ];

    /**
     * @return array{0: string,1: string, 2: int} [code, message, httpStatus]
     */
    private static function resolve(UpstreamProvider $provider, ?string $raw, ?string $upstreamCode, int $status): array
    {
        $needle = self::normalize($raw);
        $code = Str::lower(trim((string) $upstreamCode));

        $mapped = match ($provider) {
            UpstreamProvider::AiHub => self::aiHub($needle, $code),
            UpstreamProvider::ApiwayPartner => self::apiwayPartner($needle, $code),
            UpstreamProvider::ApiwayCore => self::apiwayCore($needle, $code),
            UpstreamProvider::ApiwayNumbers => self::apiwayNumbers($needle, $code),
            UpstreamProvider::Meta => self::meta($needle, $code),
            UpstreamProvider::Telegram => self::telegram($needle, $code),
            UpstreamProvider::Discord => self::discord($needle, $code),
            UpstreamProvider::TikTok => self::tiktok($needle, $code),
            UpstreamProvider::Youtube => self::youtube($needle, $code),
            UpstreamProvider::PaymentService => self::paymentService($needle, $code),
            UpstreamProvider::Email => self::email($needle, $code),
            UpstreamProvider::OpenPix => self::openPix($needle, $code),
            UpstreamProvider::MercadoPago => self::mercadoPago($needle, $code),
            UpstreamProvider::Asaas => self::asaas($needle, $code),
            UpstreamProvider::Stripe => self::stripe($needle, $code),
            UpstreamProvider::XPag => self::xpag($needle, $code),
            UpstreamProvider::Spedy => self::invoicePlatform('A Spedy', $needle, $code),
            UpstreamProvider::MetaPixel => self::metaPixel($needle, $code),
            UpstreamProvider::GoogleAnalytics => self::googleAnalytics($needle, $code),
            UpstreamProvider::Unknown => null,
        };

        if ($mapped !== null) {
            return [$mapped[0], $mapped[1], $mapped[2] ?? self::statusFor($status)];
        }

        return [$provider->value.'_unavailable', self::genericFor($provider, $status), self::statusFor($status)];
    }

    /**
     * The vaguest honest sentence for a provider we could not read.
     *
     * Split on whether the upstream said "you sent something wrong" (4xx, which
     * for the customer means "the thing you asked for was not accepted") or
     * "I am broken" (everything else) — those two need different next actions
     * even when we have nothing else to say.
     */
    private static function genericFor(UpstreamProvider $provider, int $status): string
    {
        if ($status >= 400 && $status < 500 && $status !== 429) {
            return match ($provider) {
                UpstreamProvider::ApiwayNumbers => 'Não foi possível contratar este número com as opções escolhidas. Selecione outro aplicativo ou DDD e tente novamente.',
                UpstreamProvider::AiHub => 'O serviço de IA não aceitou esta configuração. Revise as opções do agente e, se persistir, fale com o suporte.',
                UpstreamProvider::ApiwayCore => 'O WhatsApp desta conexão não aceitou esta operação. Verifique se o número está conectado e tente novamente.',
                // Never "revise seus dados" for a payment we could not read:
                // the overwhelming majority of unrecognised refusals here are
                // configuration on our side, and sending someone back to
                // re-check a card that was fine is the worst of both.
                UpstreamProvider::PaymentService => 'Não foi possível concluir este pagamento. Tente novamente ou use outro meio de pagamento.',
                UpstreamProvider::OpenPix, UpstreamProvider::MercadoPago, UpstreamProvider::Asaas, UpstreamProvider::Stripe, UpstreamProvider::XPag => 'A cobrança não foi aceita pelo provedor de pagamento. Revise o valor e a configuração da integração.',
                UpstreamProvider::Spedy => 'A nota fiscal não foi aceita pelo emissor. Revise os dados do cliente, o valor e a configuração fiscal da integração.',
                UpstreamProvider::MetaPixel, UpstreamProvider::GoogleAnalytics => 'O evento não foi aceito. Revise a configuração da integração e do nó de Pixel.',
                UpstreamProvider::Youtube => 'O YouTube não aceitou esta operação. Revise os dados do vídeo e tente novamente.',
                default => 'Não foi possível concluir esta operação. Revise os dados e tente novamente.',
            };
        }

        return match ($provider) {
            UpstreamProvider::OpenPix => 'Não foi possível falar com a OpenPix agora. Tente novamente em instantes.',
            UpstreamProvider::MercadoPago => 'Não foi possível falar com o Mercado Pago agora. Tente novamente em instantes.',
            UpstreamProvider::Asaas => 'Não foi possível falar com o Asaas agora. Tente novamente em instantes.',
            UpstreamProvider::Stripe => 'Não foi possível falar com a Stripe agora. Tente novamente em instantes.',
            UpstreamProvider::XPag => 'Não foi possível falar com a XPag agora. Tente novamente em instantes.',
            UpstreamProvider::Spedy => 'Não foi possível falar com a Spedy agora. Tente novamente em instantes.',
            UpstreamProvider::MetaPixel => 'Não foi possível enviar o evento para a Meta agora. Tente novamente em instantes.',
            UpstreamProvider::GoogleAnalytics => 'Não foi possível enviar o evento para o Google Analytics agora. Tente novamente em instantes.',
            UpstreamProvider::AiHub => 'O serviço de IA está indisponível no momento. Tente novamente em instantes.',
            UpstreamProvider::ApiwayPartner => 'Não foi possível preparar o número de WhatsApp agora. Tente novamente em instantes.',
            UpstreamProvider::ApiwayCore => 'Não foi possível falar com o WhatsApp desta conexão. Verifique se o número está conectado e tente novamente.',
            UpstreamProvider::ApiwayNumbers => 'A contratação de números está indisponível no momento. Tente novamente em instantes.',
            UpstreamProvider::Youtube => 'Não foi possível falar com o YouTube agora. Tente novamente em instantes.',
            UpstreamProvider::PaymentService => 'Não foi possível processar o pagamento agora. Tente novamente em instantes.',
            UpstreamProvider::Email => 'Não foi possível falar com o servidor de e-mail. Verifique a conexão e tente novamente.',
            default => 'Não foi possível concluir a ação no canal agora. Tente novamente em instantes.',
        };
    }

    /**
     * Never answer a 401/403 from *them* with a 401 to *us*: the SPA signs the
     * user out on any 401, so an expired provider token used to look like an
     * expired session and log the agent out mid-shift.
     */
    private static function statusFor(int $status): int
    {
        return match (true) {
            in_array($status, [401, 403, 419], true) => 502,
            $status === 429 => 429,
            $status >= 400 && $status < 500 => 422,
            $status >= 500 => 502,
            default => 502,
        };
    }

    // --- Per-provider dictionaries ------------------------------------------
    //
    // Each returns [code, message] or [code, message, httpStatus], or null to
    // fall through to the generic copy.

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function aiHub(string $m, string $code): ?array
    {
        return match (true) {
            // The one AI Hub failure with a fix the customer owns, and the one
            // that used to arrive as "Provider credential not found or disabled"
            // — which reads like a broken account rather than an unset field.
            str_contains($m, 'credential not found'),
            str_contains($m, 'credential is disabled'),
            str_contains($m, 'credential not found or disabled') => [
                'ai_credential_invalid',
                'A chave de IA usada por este agente não está mais válida. Escolha outra chave em Agentes de IA → Credenciais e salve novamente.',
                422,
            ],

            // class-validator rejecting a field we sent. Always our bug (a hub
            // older than the payload, a typo in node data), so it must not read
            // as "fix your data".
            str_contains($m, 'must be one of'),
            str_contains($m, 'should not exist'),
            str_contains($m, 'should not be empty'),
            str_contains($m, 'must be a '),
            str_contains($m, 'must be an '),
            str_contains($m, 'must be shorter'),
            str_contains($m, 'must be longer'),
            str_contains($m, 'validation failed') => [
                'ai_invalid_configuration',
                'A configuração deste agente de IA não foi aceita pelo serviço. Revise as opções do agente e, se persistir, fale com o suporte.',
                422,
            ],

            str_contains($m, 'already exists'),
            str_contains($m, 'duplicate') => [
                'ai_name_conflict',
                'Já existe um item com esse nome. Escolha outro nome e tente novamente.',
                409,
            ],

            str_contains($m, 'not found') => [
                'ai_object_missing',
                'Este item não está mais disponível no serviço de IA. Recarregue a página e tente novamente.',
                422,
            ],

            str_contains($m, 'rate limit'),
            str_contains($m, 'too many requests'),
            $code === '429' => [
                'ai_rate_limited',
                'O serviço de IA está recebendo muitas solicitações agora. Aguarde alguns instantes e tente novamente.',
                429,
            ],

            // Transcription/TTS refusals arrive worded by whoever runs the
            // model (401 missing_permissions, quota exceeded). The customer
            // does not hold that key — we do.
            str_contains($m, 'transcription failed'),
            str_contains($m, 'speech'),
            str_contains($m, 'audio') => [
                'ai_audio_unavailable',
                'Não foi possível processar o áudio no serviço de IA neste momento. Tente novamente em instantes.',
                502,
            ],

            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function apiwayPartner(string $m, string $code): ?array
    {
        return match ($code) {
            // Not a refusal — a queue. The money is already taken and the hold
            // is retried hourly, so the copy must not sound like a dead end.
            'platform_capacity_reached' => [
                'apiway_capacity_hold',
                'No momento não há números disponíveis. Seu pedido ficou em espera e será concluído automaticamente assim que houver vaga.',
                409,
            ],
            'no_enabled_subnet_capacity' => [
                'apiway_out_of_stock',
                'Não há números de WhatsApp disponíveis no momento. Tente novamente mais tarde.',
                409,
            ],
            'location_not_available' => [
                'apiway_location_unavailable',
                'Esta localidade não está disponível para contratação.',
                422,
            ],
            'invalid_quantity' => [
                'apiway_invalid_quantity',
                'Quantidade inválida para esta contratação.',
                422,
            ],
            'invalid_cycle' => [
                'apiway_invalid_cycle',
                'Ciclo de cobrança inválido para esta contratação.',
                422,
            ],
            'not_found' => [
                'apiway_not_found',
                'Este número de WhatsApp não foi encontrado. Recarregue a página e tente novamente.',
                404,
            ],
            'invalid_body', 'invalid_state', 'confirmation_required' => [
                'apiway_rejected',
                'Não foi possível concluir esta operação com o número de WhatsApp. Recarregue a página e tente novamente.',
                422,
            ],
            // Platform-side configuration. Nothing the tenant can check, so the
            // copy says so instead of sending them to look at their own data.
            'partner_api_disabled', 'internal_token_platform_required', 'forbidden', 'apiway_unconfigured' => [
                'apiway_unavailable',
                'O WhatsApp via API Way está temporariamente indisponível. Nossa equipe já foi avisada.',
                503,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function apiwayCore(string $m, string $code): ?array
    {
        return match (true) {
            $code === 'send_timeout' => [
                'apiway_send_timeout',
                'O envio demorou demais e foi cancelado, então a mensagem não foi entregue. Tente novamente.',
                502,
            ],

            $code === 'whatsapp_rejected' => [
                'whatsapp_rejected',
                'O WhatsApp recusou esta mensagem, então ela não foi entregue.',
                422,
            ],

            $code === 'instance_not_connected' => [
                'apiway_instance_unpaired',
                'O número de WhatsApp desta conexão está desconectado, então a mensagem não foi entregue. Leia o QR Code novamente na tela da conexão.',
                422,
            ],

            // The customer's number, not the connection's: the entries below
            // would send the reader to check a number that is fine.
            str_contains($m, 'not on whatsapp') => [
                'number_not_on_whatsapp',
                'Este contato não tem WhatsApp neste número, então a mensagem não foi entregue.',
                422,
            ],

            // The session has no node behind it: the instance is no longer
            // provisioned. "not connected" sends a business owner to check
            // their phone and their wifi, the one place the problem is not.
            $code === 'node_error',
            str_contains($m, 'not connected'),
            str_contains($m, 'node_error') => [
                'apiway_instance_offline',
                'O número de WhatsApp desta conexão não está disponível no momento, então esta ação não pode ser concluída. Tente novamente em alguns minutos; se continuar, fale com o suporte.',
                422,
            ],

            str_contains($m, 'not logged'),
            str_contains($m, 'logged out'),
            str_contains($m, 'unauthorized'),
            str_contains($m, 'invalid token') => [
                'apiway_instance_unpaired',
                'O número de WhatsApp não está pareado. Leia o QR Code novamente na tela da conexão.',
                422,
            ],

            str_contains($m, 'not exists'),
            str_contains($m, 'not found') => [
                'apiway_instance_missing',
                'O número de WhatsApp desta conexão não existe mais. Conecte-a novamente para gerar um novo QR Code.',
                422,
            ],

            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function apiwayNumbers(string $m, string $code): ?array
    {
        return match (true) {
            $code === 'cap_reached' => [
                'numbers_out_of_stock',
                'Não há números disponíveis no momento. Tente novamente em instantes.',
                409,
            ],
            str_contains($m, 'ddd'),
            str_contains($m, 'indispon'),
            str_contains($m, 'unavailable') => [
                'numbers_option_unavailable',
                'Esta opção de número não está disponível agora. Escolha outro aplicativo ou DDD.',
                422,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function meta(string $m, string $code): ?array
    {
        // Meta puts the numeric code inside the message as "(#131047)" as often
        // as it sends it as a field, so both are read.
        $numeric = $code !== '' ? $code : (preg_match('/\(#(\d{2,6})\)/', $m, $hit) ? $hit[1] : '');

        return match (true) {
            // Calling (Cloud API). First, because two of these share words
            // with the messaging entries below ("not enabled", "limit").
            $numeric === '138000',
            str_contains($m, 'calling not enabled') => [
                'calling_not_enabled',
                'As ligações não estão ativadas neste número do WhatsApp. Ative-as nos detalhes da conexão.',
                422,
            ],
            $numeric === '138015' => [
                'calling_tier_too_low',
                'O WhatsApp só libera ligações para números com limite de envio de 2.000 conversas por dia ou mais. Este número ainda não chegou lá.',
                422,
            ],
            $numeric === '138018' => [
                'calling_webhook_missing',
                'O WhatsApp ainda não está enviando os eventos de ligação para a Pingly. Estamos com um problema na configuração; fale com o suporte.',
                502,
            ],
            $numeric === '138014' => [
                'calling_temporarily_disabled',
                'O WhatsApp pausou as ligações deste número por um tempo, por causa da qualidade das chamadas. Tente novamente mais tarde.',
                422,
            ],
            $numeric === '131055' => [
                'calling_uses_sip',
                'Este número recebe ligações por um servidor SIP, então elas não podem ser atendidas pelo painel.',
                422,
            ],
            in_array($numeric, ['138004', '138007'], true) => [
                'call_connect_failed',
                'Não foi possível conectar a ligação. Verifique o microfone e a internet e tente atender de novo.',
                502,
            ],
            str_contains($m, 'invalid call-id'),
            str_contains($m, 'invalid call id'),
            str_contains($m, 'already in progress'),
            str_contains($m, 'already completed'),
            str_contains($m, 'already failed') => [
                'call_unavailable',
                'Esta ligação já terminou ou não está mais disponível.',
                409,
            ],

            $numeric === '131047',
            str_contains($m, 're-engagement message'),
            str_contains($m, 'outside the allowed window'),
            str_contains($m, '24 hour') => [
                'messaging_window_closed',
                'A janela de 24 horas para responder este contato já fechou. Envie um template aprovado para reabrir a conversa.',
                422,
            ],

            // Test mode: the WABA can only message numbers registered in Meta
            // Business. Worth its own entry because it looks like a delivery
            // failure and is really an account that was never taken live —
            // the campaign will fail for every recipient until it is.
            str_contains($m, 'not in allowed list') => [
                'recipient_not_allowed',
                'Este número não está na lista de destinatários permitidos da conta do WhatsApp. '
                    .'Enquanto a conta estiver em modo de teste, só é possível enviar para os números cadastrados no Meta Business.',
                422,
            ],

            $numeric === '131026',
            str_contains($m, 'message undeliverable') => [
                'recipient_unreachable',
                'Não foi possível entregar a mensagem. Confirme se o número tem WhatsApp ativo.',
                422,
            ],

            $numeric === '190',
            $numeric === '463',
            str_contains($m, 'session has expired'),
            str_contains($m, 'access token'),
            str_contains($m, 'oauthexception') => [
                'channel_reauth_required',
                'A conexão com este canal expirou. Reconecte a conta na tela de Conexões para voltar a enviar mensagens.',
                422,
            ],

            in_array($numeric, ['10', '200', '3'], true),
            str_contains($m, 'does not have permission'),
            str_contains($m, 'permission for this action') => [
                'channel_permission_missing',
                'A conta conectada não tem as permissões necessárias para esta ação. Reconecte o canal concedendo todas as permissões pedidas.',
                422,
            ],

            in_array($numeric, ['4', '80007', '130429', '131056', '613'], true),
            str_contains($m, 'rate limit'),
            str_contains($m, 'too many'),
            str_contains($m, 'throttl') => [
                'channel_rate_limited',
                'O canal atingiu o limite de envios por agora. Aguarde alguns minutos antes de tentar de novo.',
                429,
            ],

            // Creating a template whose name is taken. Checked before the
            // template family below, which is about *sending*: telling someone
            // to "revise the approved model" when what they hit is a name
            // collision sends them to inspect a template that is fine.
            str_contains($m, 'already exists'),
            $numeric === '2388024' => [
                'template_name_conflict',
                'Já existe um template com esse nome nesta conta do WhatsApp. Escolha outro nome.',
                422,
            ],

            str_starts_with($numeric, '132'),
            str_contains($m, 'template') => [
                'template_rejected',
                'O template usado não está aprovado ou os parâmetros não conferem com o modelo aprovado. Revise o template antes de enviar.',
                422,
            ],

            str_starts_with($numeric, '133'),
            str_contains($m, 'pin'),
            str_contains($m, 'two-step') => [
                'number_registration_failed',
                'Não foi possível registrar este número. Confirme com o provedor atual que a verificação em duas etapas está desativada e tente novamente.',
                422,
            ],

            $numeric === '131051',
            str_contains($m, 'unsupported message type') => [
                'unsupported_message_type',
                'Este tipo de mensagem não é aceito por este canal.',
                422,
            ],

            // Publishing: Meta names the exact defect ("not a valid JPEG",
            // "aspect ratio"), which is genuinely useful — but only if you know
            // it is talking about the file you just picked. Say that instead,
            // and list what it actually checks.
            in_array($numeric, ['9004', '2207003', '2207004', '2207005', '2207020', '2207026', '36003'], true),
            str_contains($m, 'not a valid jpeg'),
            str_contains($m, 'aspect ratio'),
            str_contains($m, 'media upload'),
            str_contains($m, 'unable to fetch') => [
                'media_rejected',
                'O arquivo enviado não foi aceito pelo canal. Confira o formato (JPEG ou MP4), o tamanho e a proporção da imagem ou do vídeo e tente novamente.',
                422,
            ],

            $numeric === '100',
            str_contains($m, 'invalid parameter') => [
                'channel_rejected_content',
                'O canal não aceitou este conteúdo. Revise o texto, o anexo e o destinatário e tente novamente.',
                422,
            ],

            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function telegram(string $m, string $code): ?array
    {
        return match (true) {
            str_contains($m, 'blocked by the user') => [
                'recipient_blocked',
                'Este contato bloqueou o bot no Telegram, então não é possível enviar mensagens para ele.',
                422,
            ],
            str_contains($m, 'chat not found') => [
                'recipient_unreachable',
                'Esta conversa não existe mais no Telegram.',
                422,
            ],
            str_contains($m, 'unauthorized'),
            str_contains($m, 'bot token') => [
                'channel_reauth_required',
                'O token deste bot do Telegram não é mais válido. Atualize as credenciais da conexão.',
                422,
            ],
            str_contains($m, 'too many requests'),
            str_contains($m, 'retry after') => [
                'channel_rate_limited',
                'O Telegram limitou os envios por agora. Aguarde alguns minutos antes de tentar de novo.',
                429,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function discord(string $m, string $code): ?array
    {
        return match (true) {
            str_contains($m, 'cannot send messages to this user'),
            $code === '50007' => [
                'recipient_unreachable',
                'Não é possível enviar mensagem direta para este usuário no Discord. Ele precisa compartilhar um servidor com o bot e aceitar DMs.',
                422,
            ],
            str_contains($m, 'missing access'),
            str_contains($m, 'missing permissions') => [
                'channel_permission_missing',
                'O bot não tem permissão para esta ação no Discord.',
                422,
            ],
            str_contains($m, 'unauthorized'),
            str_contains($m, 'invalid token'),
            $code === '401' => [
                'channel_reauth_required',
                'O token deste bot do Discord não é mais válido. Atualize as credenciais da conexão.',
                422,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function tiktok(string $m, string $code): ?array
    {
        return match (true) {
            // Posting (Accounts API). Codes are TikTok's publish failure
            // reasons, and the first one is ours: the media host is not yet
            // proven to TikTok, which is a platform setting, never the
            // customer's file.
            $code === 'url_unverified' => [
                'tiktok_url_unverified',
                'A publicação no TikTok ainda não está liberada nesta plataforma. Fale com o suporte.',
                503,
            ],
            $code === 'spam_risk_too_many_posts' => [
                'tiktok_daily_limit',
                'Esta conta atingiu o limite de publicações pela integração nas últimas 24 horas (até 15 vídeos por dia). Tente mais tarde ou publique pelo app do TikTok.',
                429,
            ],
            $code === 'spam_risk_user_banned_from_posting' => [
                'tiktok_posting_blocked',
                'O TikTok bloqueou novas publicações desta conta.',
                422,
            ],
            $code === 'spam_risk_text' => [
                'tiktok_caption_refused',
                'O TikTok recusou a legenda por considerá-la arriscada ou spam. Revise o texto e tente de novo.',
                422,
            ],
            $code === 'spam_risk' => [
                'tiktok_spam_risk',
                'O TikTok considerou esta publicação arriscada e a recusou. Evite publicar várias vezes seguidas.',
                422,
            ],
            $code === 'duration_check_failed' => [
                'tiktok_duration',
                'A duração do vídeo não foi aceita pelo TikTok. Use um vídeo com pelo menos 3 segundos e dentro do limite da conta.',
                422,
            ],
            $code === 'frame_rate_check_failed' => [
                'tiktok_frame_rate',
                'O vídeo precisa ter entre 23 e 60 quadros por segundo.',
                422,
            ],
            $code === 'picture_size_check_failed' => [
                'tiktok_resolution',
                'O arquivo é pequeno demais: o TikTok exige pelo menos 360 pixels de largura e de altura.',
                422,
            ],
            $code === 'file_format_check_failed' => [
                'tiktok_file_format',
                'O TikTok não aceitou o formato do arquivo. Use vídeo MP4, MOV ou WEBM, ou fotos JPG.',
                422,
            ],
            $code === 'video_pull_failed',
            $code === 'photo_pull_failed',
            $code === 'internal' => [
                'tiktok_publish_retry',
                'O TikTok não conseguiu buscar o arquivo desta vez. Tente publicar novamente.',
                502,
            ],
            $code === 'auth_removed' => [
                'channel_reauth_required',
                'A conta do TikTok removeu o acesso durante a publicação. Reconecte a conta na tela de Conexões.',
                422,
            ],
            $code === '40100',
            $code === '40133' => [
                'channel_rate_limited',
                'O TikTok limitou as requisições por agora. Aguarde um minuto e tente de novo.',
                429,
            ],
            str_contains($m, 'window'),
            str_contains($m, 'janela') => [
                'messaging_window_closed',
                'A janela de 48 horas para responder este contato já fechou no TikTok.',
                422,
            ],
            str_contains($m, 'access token'),
            str_contains($m, 'expired') => [
                'channel_reauth_required',
                'A conexão com o TikTok expirou. Reconecte a conta na tela de Conexões.',
                422,
            ],
            default => null,
        };
    }

    /**
     * Google answers with a stable `reason` (errors[0].reason, or the OAuth
     * `error`), so this branches on that, with the prose as a fallback.
     *
     * The quota cases are worded as ours, because they are: every workspace's
     * calls are billed to the platform's one Google project.
     *
     * @return array{0: string, 1: string, 2?: int}|null
     */
    private static function youtube(string $m, string $code): ?array
    {
        return match (true) {
            $code === 'quotaexceeded',
            $code === 'dailylimitexceeded' => [
                'youtube_quota_exceeded',
                'O limite diário de uso do YouTube nesta plataforma acabou. Ele é renovado à meia-noite (horário do Pacífico) — tente novamente depois disso.',
                429,
            ],
            $code === 'uploadlimitexceeded',
            str_contains($m, 'upload limit') => [
                'youtube_upload_limit',
                'Este canal atingiu o limite de envios do YouTube por hoje. Tente novamente amanhã.',
                429,
            ],
            $code === 'ratelimitexceeded',
            $code === 'userratelimitexceeded' => [
                'channel_rate_limited',
                'O YouTube limitou as requisições por agora. Aguarde alguns minutos e tente de novo.',
                429,
            ],
            $code === 'youtubesignuprequired',
            $code === 'channelnotfound' => [
                'youtube_channel_missing',
                'Esta conta Google não tem um canal do YouTube. Crie o canal no YouTube e conecte novamente.',
                422,
            ],
            $code === 'commentsdisabled' => [
                'youtube_comments_disabled',
                'Os comentários estão desativados neste vídeo.',
                422,
            ],
            $code === 'videonotfound',
            $code === 'commentnotfound',
            $code === 'notfound' => [
                'youtube_not_found',
                'Este item não existe mais no YouTube. Atualize a página.',
                422,
            ],
            $code === 'invalidpublishat' => [
                'youtube_invalid_schedule',
                'O YouTube não aceitou a data de agendamento. Escolha um horário no futuro.',
                422,
            ],
            $code === 'invalidtitle',
            $code === 'invaliddescription',
            $code === 'invalidtags',
            $code === 'invalidcategoryid',
            $code === 'invalidvideometadata' => [
                'youtube_invalid_metadata',
                'O YouTube recusou o título, a descrição, as tags ou a categoria do vídeo. Revise esses campos.',
                422,
            ],
            $code === 'forbidden',
            $code === 'insufficientpermissions',
            $code === 'operationnotsupported' => [
                'youtube_forbidden',
                'O YouTube não permite esta ação para este canal ou item.',
                422,
            ],
            // The platform's own Google client is refused (wrong secret, the
            // client deleted in the console): ours to fix, never the customer's.
            $code === 'invalid_client',
            $code === 'unauthorized_client',
            $code === 'not_configured' => [
                'youtube_not_configured',
                'A conexão com o YouTube não está funcionando nesta plataforma no momento. Fale com o suporte.',
                503,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    /**
     * The payment service answers with a stable `code`, so this dictionary
     * branches on that rather than on prose — the one integration here where
     * that is possible, because it is ours.
     *
     * Its `message` names the gateway that refused and quotes their reason
     * ("Provider account \"mp-main\" is winding down"). That sentence is written
     * for whoever operates the payment service, and it is precisely what must
     * not reach a business owner, so it stays in the log beside the reference.
     *
     * @return array{0: string, 1: string, 2?: int}|null
     */
    private static function paymentService(string $m, string $code): ?array
    {
        return match (true) {
            // Ours: no API key, no gateway account, or a vault that is down.
            // Nothing the customer can check, so nothing that reads like it.
            $code === 'payment_service_unconfigured',
            $code === 'payment_request_invalid',
            $code === 'no_usable_provider',
            $code === 'vault_unavailable',
            $code === 'provider_not_active' => [
                'payment_unavailable',
                'Os pagamentos estão indisponíveis no momento. Já estamos verificando — tente novamente em instantes.',
                502,
            ],

            // The issuer said no. `decline` on the payment carries whether a
            // retry is worth anything; here we only have the refusal itself.
            $code === 'payment_declined',
            $code === 'instrument_rejected' => [
                'payment_declined',
                'O pagamento foi recusado pelo banco emissor. Confira os dados do cartão ou use outro meio de pagamento.',
                422,
            ],

            // Refused before any network call. The one case worth naming
            // separately: this gateway keeps cards only as a checkout
            // convenience and asks for the security code every time, so an
            // automatic renewal on it is impossible — and that is ours to fix,
            // not something the customer can retry into working.
            // The service cannot charge in this workspace's money at all — a
            // country we opened before its rails were connected. Not their card,
            // not their data, and not something a retry fixes, so it must not
            // read like any of those. Narrow on purpose: the word "currency"
            // alone appears in refusals that are nothing to do with this.
            $code === 'currency_not_supported',
            $code === 'unsupported_currency',
            str_contains($m, 'currency is not supported'),
            str_contains($m, 'unsupported currency') => [
                'currency_unsupported',
                'Ainda não é possível cobrar na moeda do seu país. Nossa equipe já está trabalhando nisso.',
                422,
            ],

            str_contains($m, 'merchant-initiated'),
            str_contains($m, 'merchant initiated') => [
                'card_autorenew_unsupported',
                'A cobrança automática no cartão não está disponível no momento. Use Pix para continuar com o plano.',
                422,
            ],

            // A gateway refusing the *shape* of our order reference — dLocal Go
            // takes only [A-Za-z0-9-_] and calls the field `invoiceId`. Nothing
            // about it is the customer's: they never see this string and cannot
            // influence it, so the generic payment_refused copy below ("revise o
            // valor e o meio de pagamento") would send them to check a card that
            // was never the problem.
            str_contains($m, 'order reference'),
            str_contains($m, 'invoiceid') => [
                'payment_reference_invalid',
                'Não foi possível iniciar esta cobrança. Já estamos verificando — tente novamente em instantes.',
                502,
            ],

            $code === 'payment_refused' => [
                'payment_refused',
                'Esta cobrança não foi aceita. Revise o valor e o meio de pagamento e tente novamente.',
                422,
            ],

            // Storing a card was attempted without recorded consent — a bug on
            // our side, since the checkout is what collects it.
            $code === 'consent_required' => [
                'payment_consent_missing',
                'Não foi possível salvar este meio de pagamento. Tente novamente e, se persistir, fale com o suporte.',
                422,
            ],

            $code === 'unsupported_instrument',
            $code === 'instrument_not_chargeable' => [
                'payment_method_unavailable',
                'Este meio de pagamento não pode ser usado agora. Escolha outro para continuar.',
                422,
            ],

            $code === 'refund_refused',
            $code === 'refund_declined' => [
                'refund_failed',
                'Não foi possível estornar esta cobrança. Fale com o suporte informando o código abaixo.',
                422,
            ],

            // Two requests with the same idempotency key in flight. Genuinely
            // transient, and the honest instruction is to wait.
            $code === 'idempotency_in_flight' => [
                'payment_in_progress',
                'Este pagamento já está sendo processado. Aguarde alguns instantes antes de tentar de novo.',
                409,
            ],

            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function email(string $m, string $code): ?array
    {
        return match (true) {
            str_contains($m, 'authentication'),
            str_contains($m, 'autenticacao'),
            str_contains($m, '535'),
            str_contains($m, 'invalid credentials') => [
                'email_auth_failed',
                'O servidor de e-mail recusou o usuário ou a senha. Atualize as credenciais desta caixa.',
                422,
            ],
            str_contains($m, 'certificate'),
            str_contains($m, 'ssl'),
            str_contains($m, 'tls') => [
                'email_tls_failed',
                'Não foi possível estabelecer uma conexão segura com o servidor de e-mail. Confira servidor, porta e tipo de segurança.',
                422,
            ],
            str_contains($m, 'timed out'),
            str_contains($m, 'timeout'),
            str_contains($m, 'connection refused') => [
                'email_unreachable',
                'O servidor de e-mail não respondeu. Confira servidor e porta e tente novamente.',
                502,
            ],
            default => null,
        };
    }

    // --- The workspace's own accounts (Integrations page) -------------------
    //
    // Unlike every dictionary above, the fix here is usually the customer's:
    // they pasted the key, they own the account, they can open its dashboard.
    // So the copy names the app and says where to go — which is still the
    // rule, not an exception to it: the actionable sentence, in our words.

    /**
     * What every connected account has in common: a key that stopped working,
     * and a provider asking us to slow down. Callers pass the HTTP status as
     * the code for 401/403/429, because that is the one signal every vendor's
     * wording agrees on.
     *
     * @return array{0: string, 1: string, 2?: int}|null
     */
    private static function connectedAccount(string $app, string $m, string $code): ?array
    {
        return match (true) {
            in_array($code, ['401', '403'], true),
            str_contains($m, 'unauthorized'),
            str_contains($m, 'invalid token'),
            str_contains($m, 'invalid_token'),
            str_contains($m, 'invalid access token') => [
                'integration_credentials_invalid',
                "{$app} recusou a chave cadastrada. Atualize as credenciais em Configurações → Integrações.",
                422,
            ],

            $code === '429',
            str_contains($m, 'too many requests'),
            str_contains($m, 'rate limit') => [
                'integration_rate_limited',
                "{$app} está limitando as requisições agora. Tente novamente em instantes.",
                429,
            ],

            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function openPix(string $m, string $code): ?array
    {
        return self::connectedAccount('A OpenPix', $m, $code) ?? match (true) {
            str_contains($m, 'appid'),
            str_contains($m, 'app id') => [
                'integration_credentials_invalid',
                'A OpenPix recusou o AppID cadastrado. Gere um novo em API/Plugins e atualize a integração.',
                422,
            ],
            str_contains($m, 'taxid'),
            str_contains($m, 'cpf'),
            str_contains($m, 'cnpj') => [
                'payment_payer_document_invalid',
                'A OpenPix recusou o CPF/CNPJ do pagador. Confira a variável usada no nó de pagamento.',
                422,
            ],
            str_contains($m, 'value must'),
            str_contains($m, 'invalid value'),
            str_contains($m, 'valor') => [
                'payment_amount_invalid',
                'A OpenPix não aceitou o valor desta cobrança. Confira o valor configurado no fluxo.',
                422,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function mercadoPago(string $m, string $code): ?array
    {
        return self::connectedAccount('O Mercado Pago', $m, $code) ?? match (true) {
            // No Pix key on the account. The most common reason a brand-new
            // integration fails its very first Pix, and fixable in two minutes
            // in the Mercado Pago app — worth naming precisely.
            $code === '13253',
            str_contains($m, 'without key enabled'),
            str_contains($m, 'key enabled for qr') => [
                'payment_pix_key_missing',
                'Sua conta do Mercado Pago não tem uma chave Pix cadastrada. Cadastre uma chave Pix no app do Mercado Pago e tente novamente.',
                422,
            ],
            str_contains($m, 'payer.email'),
            str_contains($m, 'payer email') => [
                'payment_payer_email_invalid',
                'O Mercado Pago recusou o e-mail do pagador. Defina um e-mail padrão na integração ou use uma variável com um e-mail válido.',
                422,
            ],
            str_contains($m, 'identification'),
            str_contains($m, 'cpf'),
            str_contains($m, 'cnpj') => [
                'payment_payer_document_invalid',
                'O Mercado Pago recusou o CPF/CNPJ do pagador. Confira a variável usada no nó de pagamento.',
                422,
            ],
            str_contains($m, 'date_of_expiration'),
            str_contains($m, 'expiration') => [
                'payment_expiration_invalid',
                'O Mercado Pago não aceitou o prazo desta cobrança. Para Pix, use um prazo entre 30 minutos e 30 dias.',
                422,
            ],
            str_contains($m, 'transaction_amount'),
            str_contains($m, 'unit_price') => [
                'payment_amount_invalid',
                'O Mercado Pago não aceitou o valor desta cobrança. Confira o valor configurado no fluxo.',
                422,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function metaPixel(string $m, string $code): ?array
    {
        return match (true) {
            $code === '190',
            str_contains($m, 'session has expired'),
            str_contains($m, 'error validating access token') => [
                'integration_credentials_invalid',
                'A Meta recusou o token da API de Conversões. Gere um novo no Gerenciador de Eventos e atualize a integração.',
                422,
            ],
            str_contains($m, 'does not exist'),
            str_contains($m, 'cannot be loaded'),
            str_contains($m, 'missing permissions') => [
                'pixel_not_found',
                'O Pixel informado não existe ou o token não tem acesso a ele. Confira o ID do Pixel e o token na integração.',
                422,
            ],
            // "(#100) Missing Permission", singular and with no subcode: the
            // pixel exists, the token is valid, and it is not allowed this
            // call. Before this arm it fell to code 100 below and told the
            // customer to fix an event that had not been sent.
            str_contains($m, 'missing permission') => [
                'pixel_permission_missing',
                'O token não tem permissão para usar este Pixel. Gere um novo em Gerenciador de Eventos → seu Pixel → Configurações → API de Conversões e atualize a integração.',
                422,
            ],
            // Graph's catch-all for a field it did not like — here, almost
            // always an event name or parameter the author typed.
            $code === '100' => [
                'pixel_event_rejected',
                'A Meta recusou este evento. Revise o nome e os parâmetros do evento no nó de Pixel.',
                422,
            ],
            default => self::connectedAccount('A Meta', $m, $code),
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function googleAnalytics(string $m, string $code): ?array
    {
        return match (true) {
            str_contains($m, 'measurement_id'),
            str_contains($m, 'measurement id') => [
                'pixel_not_found',
                'O Google Analytics não reconheceu o ID de métricas. Confira o ID (G-...) na integração.',
                422,
            ],
            str_contains($m, 'api_secret') => [
                'integration_credentials_invalid',
                'O Google Analytics recusou o API secret. Crie um novo no fluxo de dados e atualize a integração.',
                422,
            ],
            str_contains($m, 'event name'),
            str_contains($m, 'events[') => [
                'pixel_event_rejected',
                'O Google Analytics recusou este evento. Revise o nome e os parâmetros do evento no nó de Pixel.',
                422,
            ],
            default => self::connectedAccount('O Google Analytics', $m, $code),
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function asaas(string $m, string $code): ?array
    {
        return self::connectedAccount('O Asaas', $m, $code) ?? match (true) {
            str_contains($m, 'access_token'),
            str_contains($m, 'chave de api'),
            $code === 'invalid_access_token' => [
                'integration_credentials_invalid',
                'O Asaas recusou a chave de API cadastrada. Gere uma nova em Integrações → Chaves de API e atualize a integração.',
                422,
            ],
            $code === 'payer_document_required',
            str_contains($m, 'cpfcnpj'),
            str_contains($m, 'cpf'),
            str_contains($m, 'cnpj') => [
                'payment_payer_document_invalid',
                'O Asaas recusou o CPF/CNPJ do pagador. Confira a variável usada no nó de pagamento.',
                422,
            ],
            // The account's commercial data is incomplete or not approved yet —
            // the most common reason a brand-new Asaas account refuses charges.
            str_contains($m, 'dados comerciais'),
            str_contains($m, 'aprovacao'),
            str_contains($m, 'conta nao') => [
                'payment_account_not_ready',
                'Sua conta do Asaas ainda não pode emitir cobranças. Complete e aprove os dados comerciais no painel do Asaas.',
                422,
            ],
            str_contains($m, 'pix') && str_contains($m, 'chave') => [
                'payment_pix_key_missing',
                'Sua conta do Asaas não tem uma chave Pix cadastrada. Cadastre uma chave Pix no Asaas e tente novamente.',
                422,
            ],
            str_contains($m, 'value'),
            str_contains($m, 'valor') => [
                'payment_amount_invalid',
                'O Asaas não aceitou o valor desta cobrança. Confira o valor configurado no fluxo.',
                422,
            ],
            default => null,
        };
    }

    /** @return array{0: string, 1: string, 2?: int}|null */
    private static function stripe(string $m, string $code): ?array
    {
        return self::connectedAccount('A Stripe', $m, $code) ?? match (true) {
            in_array($code, ['api_key_expired', 'invalid_api_key'], true) => [
                'integration_credentials_invalid',
                'A Stripe recusou a chave cadastrada. Gere uma nova em Desenvolvedores → Chaves de API e atualize a integração.',
                422,
            ],
            // A restricted key without the permission this call needs.
            $code === 'secret_key_required',
            str_contains($m, 'does not have the required permissions'),
            str_contains($m, 'restricted key') => [
                'integration_permission_missing',
                'A chave da Stripe não tem permissão para criar links de pagamento. Use a chave secreta ou dê à chave restrita acesso de escrita a Checkout Sessions e Webhook Endpoints.',
                422,
            ],
            $code === 'amount_too_small',
            str_contains($m, 'amount must') => [
                'payment_amount_invalid',
                'A Stripe não aceitou o valor desta cobrança. O mínimo é R$ 0,50.',
                422,
            ],
            str_contains($m, 'currency'),
            str_contains($m, 'brl') => [
                'payment_currency_unsupported',
                'Sua conta da Stripe não aceita cobranças em reais. Confira a moeda e o país da conta na Stripe.',
                422,
            ],
            str_contains($m, 'expires_at') => [
                'payment_expiration_invalid',
                'A Stripe não aceitou o prazo desta cobrança. Links da Stripe duram entre 30 minutos e 24 horas.',
                422,
            ],
            str_contains($m, 'url') && str_contains($m, 'invalid') => [
                'integration_settings_invalid',
                'A Stripe recusou a página após o pagamento configurada na integração. Use um endereço completo, começando com https://.',
                422,
            ],
            default => null,
        };
    }

    /**
     * XPag answers every refusal with a stable `error_code`, and its docs say
     * to branch on that rather than on the sentence. The gateway driver puts
     * the code into the raw text as well (`[permission_denied]`), because for
     * 401/403/429 CallsProvider replaces the code with the status — and a
     * 403 here means two different things: a key that is switched off, and a
     * key that is fine but was not given the cash-in permission.
     *
     * @return array{0: string, 1: string, 2?: int}|null
     */
    private static function xpag(string $m, string $code): ?array
    {
        $is = fn (string $xpagCode) => $code === $xpagCode || str_contains($m, '['.$xpagCode.']');

        return match (true) {
            $is('permission_denied') => [
                'integration_permission_missing',
                'A chave da XPag não tem a permissão necessária. Em Integrações → API, ative a permissão de cash-in na chave e tente novamente.',
                422,
            ],
            $is('key_inactive') => [
                'integration_credentials_invalid',
                'A chave da XPag está desativada. Ative-a ou gere uma nova em Integrações → API e atualize a integração.',
                422,
            ],
            $is('missing_credentials'),
            $is('invalid_credentials') => [
                'integration_credentials_invalid',
                'A XPag recusou o Client ID e o Client secret cadastrados. Confira os dois em Integrações → API e atualize a integração.',
                422,
            ],
            // Refused here before any call: Pix only exists in reais.
            $is('pix_requires_brl') => [
                'payment_currency_unsupported',
                'A XPag só gera Pix em reais, e este workspace cobra em outra moeda.',
                422,
            ],
            $is('currency_not_supported'),
            $is('currency_not_enabled') => [
                'payment_currency_unsupported',
                'Sua conta da XPag não está habilitada para receber Pix em reais. Ative a moeda BRL no painel da XPag.',
                422,
            ],
            $is('kyc_required') => [
                'payment_account_not_ready',
                'Sua conta da XPag ainda não pode receber cobranças. Conclua a verificação de identidade (KYC) no painel da XPag.',
                422,
            ],
            $is('amount_below_min') => [
                'payment_amount_invalid',
                'O valor desta cobrança está abaixo do mínimo aceito pela XPag. Confira o valor configurado no fluxo.',
                422,
            ],
            $is('amount_above_limit') => [
                'payment_amount_invalid',
                'O valor desta cobrança está acima do limite da sua conta na XPag. Confira o valor configurado no fluxo ou o limite no painel da XPag.',
                422,
            ],
            $is('invalid_amount') => [
                'payment_amount_invalid',
                'A XPag não aceitou o valor desta cobrança. Confira o valor configurado no fluxo.',
                422,
            ],
            $is('too_many_pending') => [
                'payment_too_many_pending',
                'A XPag atingiu o limite de cobranças pendentes nesta conta. Aguarde algumas serem pagas ou vencerem e tente novamente.',
                422,
            ],
            str_contains($m, 'document'),
            str_contains($m, 'cpf'),
            str_contains($m, 'cnpj') => [
                'payment_payer_document_invalid',
                'A XPag recusou o CPF/CNPJ do pagador. Confira a variável usada no nó de pagamento.',
                422,
            ],
            $is('rate_limited') => [
                'integration_rate_limited',
                'A XPag está limitando as requisições agora. Tente novamente em instantes.',
                429,
            ],
            default => self::connectedAccount('A XPag', $m, $code),
        };
    }

    /**
     * A nota fiscal platform — the request refused, or the prefeitura/SEFAZ
     * rejecting the document afterwards (those arrive with status 422 from
     * the driver). Only the rejections whose fix is obvious from their words
     * are named; everything else says where the full reason can be read.
     *
     * @return array{0: string, 1: string, 2?: int}|null
     */
    private static function invoicePlatform(string $app, string $m, string $code): ?array
    {
        return self::connectedAccount($app, $m, $code) ?? match (true) {
            str_contains($m, 'certificado'),
            str_contains($m, 'certificate') => [
                'invoice_certificate_problem',
                "{$app} não conseguiu assinar a nota: o certificado digital da empresa está ausente, vencido ou inválido. Atualize o certificado no painel do emissor.",
                422,
            ],
            str_contains($m, 'codigo de servico'),
            str_contains($m, 'item da lista'),
            str_contains($m, 'servicecode'),
            str_contains($m, 'service code'),
            str_contains($m, 'cnae') => [
                'invoice_service_code_invalid',
                'A prefeitura recusou o código de serviço da nota. Confira o código LC 116, o código municipal ou o CNAE configurados na integração.',
                422,
            ],
            str_contains($m, 'tomador'),
            str_contains($m, 'cpf'),
            str_contains($m, 'cnpj'),
            str_contains($m, 'federaltaxnumber') => [
                'invoice_customer_document_invalid',
                'A nota foi recusada pelos dados do cliente (CPF/CNPJ ou nome). Confira as variáveis usadas no nó de nota fiscal.',
                422,
            ],
            str_contains($m, 'endereco'),
            str_contains($m, 'cep'),
            str_contains($m, 'municipio'),
            str_contains($m, 'address') => [
                'invoice_customer_address_required',
                'A prefeitura exige o endereço do cliente nesta nota. Preencha o endereço no nó de nota fiscal.',
                422,
            ],
            str_contains($m, 'aliquota'),
            str_contains($m, 'iss') && str_contains($m, 'invalid') => [
                'invoice_tax_invalid',
                'A prefeitura recusou a tributação da nota (alíquota ou ISS). Revise a configuração fiscal da empresa no painel do emissor.',
                422,
            ],
            str_contains($m, 'invoice rejected'),
            $code === 'invoice_rejected',
            str_starts_with($code, 'spd'),
            $code !== '' && ctype_digit($code) => [
                'invoice_rejected',
                "A nota fiscal foi rejeitada pela prefeitura. O motivo completo está no painel da {$app}.",
                422,
            ],
            default => null,
        };
    }

    // --- Plumbing -----------------------------------------------------------

    /** Lowercased, accent-free, so the dictionaries can match on plain ASCII. */
    private static function normalize(?string $raw): string
    {
        return Str::lower(Str::ascii((string) $raw));
    }

    /**
     * Write the upstream's own words down — once, here — and mint the short
     * reference that goes back to the customer.
     *
     * The reference is the whole point of logging at translation time rather
     * than at the call site: without it, "não foi possível concluir" is
     * indistinguishable from every other instance of itself in a support
     * conversation, and nobody can find the log line that explains it.
     *
     * @param  array<string, mixed>  $context
     */
    private static function log(
        UpstreamProvider $provider,
        ?string $raw,
        ?string $upstreamCode,
        int $status,
        string $code,
        array $context,
    ): string {
        $ref = Str::lower(Str::random(8));

        Log::warning('Upstream failure translated for the customer', array_merge($context, [
            'ref' => $ref,
            'provider' => $provider->value,
            'upstream_status' => $status,
            'upstream_code' => $upstreamCode,
            'upstream_message' => $raw === null ? null : Str::limit($raw, 2000, ''),
            'code' => $code,
        ]));

        return $ref;
    }

    /**
     * What an HTTP upstream answered, in the shape kept for operators:
     * endpoint (no query string — it can carry keys), status, and the body.
     *
     * @return array{method: ?string, endpoint: ?string, http_status: int, request: ?array, body: mixed}
     */
    public static function httpDetails(Response $response): array
    {
        $request = $response->transferStats?->getRequest();
        $uri = $request?->getUri() ?? $response->effectiveUri();
        $body = $response->json();

        $sent = $request ? json_decode((string) $request->getBody(), true) : null;

        return [
            'method' => $request?->getMethod(),
            'endpoint' => $uri ? $uri->getScheme().'://'.$uri->getHost().$uri->getPath() : null,
            'http_status' => $response->status(),
            // What we sent, minus anything that pays or authenticates: a card
            // token is single-use but still a card, and this lands in a table.
            'request' => is_array($sent) ? self::redact($sent) : null,
            'body' => is_array($body) ? $body : Str::limit($response->body(), 4000),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_string($key) && preg_match('/token|secret|password|cvv|security_code|card_number|authorization/i', $key)) {
                $data[$key] = '[redacted]';
            }
        }

        return $data;
    }
}
