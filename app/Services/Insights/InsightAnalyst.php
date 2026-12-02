<?php

namespace App\Services\Insights;

use App\Exceptions\Billing\CreditExhaustedException;
use App\Exceptions\UserFacingException;
use App\Models\AiHubProviderCredential;
use App\Models\InsightSetting;
use App\Models\Tenant;
use App\Services\AiAgentHub\AiAgentHubConfig;
use App\Services\AiAgentHub\AiAgentHubTenantService;
use App\Services\AiAgentHub\AiHubAccounts;
use App\Services\Credits\CreditService;
use App\Support\Errors\UpstreamError;
use App\Support\Errors\UpstreamProvider;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The AI that reads resolved conversations for the reports, and writes the
 * report summaries.
 *
 * ── Its own agent, on the workspace's key ──
 *
 * Built like the flow assistant: each workspace gets one hub agent that
 * carries the key and model it chose (its own, or one rented and charged to
 * the balance), recorded on {@see InsightSetting} rather than in
 * `ai_hub_agents`. Two reasons it is not one of the workspace's AI agents:
 * those are customer-facing and carry their knowledge base and skills into
 * every run — one workspace's bot runs on 97k input tokens — which would make
 * reading a conversation cost as much as answering a hundred; and an agent on
 * the AI Agents page could have its prompt edited away or be picked in a flow.
 *
 * ── Runs are stateless ──
 *
 * Each run gets a fresh hub conversation id, so nothing the analyst reads is
 * remembered into the next conversation — every analysis stands on the
 * transcript it was given.
 *
 * ── Handoff is off ──
 *
 * The transcript travels as the run's USER message and is full of customers
 * asking for "um atendente". The hub scans that field for handoff, so the
 * agent is written with every handoff rule off — an analysis answered with a
 * handoff is an analysis that never happened.
 */
class InsightAnalyst
{
    /** Suffix of each workspace's analyst agent at the hub, scoped `{app}_{scope}_{suffix}`. */
    public const AGENT_EXTERNAL_ID = 'insights_analyst';

    /**
     * Offered first. Reading a chat and filling a fixed form is well within a
     * small model, and this runs once per resolved conversation.
     */
    public const DEFAULT_MODEL = 'gpt-4o-mini';

    /** The code the reports page switches into its key setup on. */
    public const SETUP_REQUIRED = 'insights_setup_required';

    private string $baseUrl;

    private ?string $hubTenantId = null;

    public function __construct()
    {
        $this->baseUrl = AiAgentHubConfig::baseUrl();
    }

    /** Whether the hub can be reached at all on this deployment. */
    public static function available(): bool
    {
        return AiAgentHubConfig::tenantToken() !== null;
    }

    public function settingFor(Tenant $tenant): ?InsightSetting
    {
        return InsightSetting::with('providerCredential')
            ->where('tenant_id', $tenant->id)
            ->first();
    }

    /**
     * Put the workspace's analyst on a key and a model. The agent is written
     * before the row is saved: a choice the hub refused is not a choice the
     * page may report as made.
     */
    public function configure(Tenant $tenant, AiHubProviderCredential $credential, string $model): InsightSetting
    {
        return Cache::lock("insights:configure:{$tenant->id}", 30)->block(10, function () use ($tenant, $credential, $model) {
            $setting = InsightSetting::firstOrNew(['tenant_id' => $tenant->id]);
            $setting->ai_hub_provider_credential_id = $credential->id;
            $setting->model = $model;
            $setting->setRelation('providerCredential', $credential);

            $this->pushAgent($setting);
            $setting->save();

            return $setting->fresh('providerCredential');
        });
    }

    /**
     * The setting, refusing when there is nothing to run on — or nothing to
     * pay for it with.
     *
     * @throws UserFacingException when no key is set up
     * @throws CreditExhaustedException when a rented key has an empty wallet behind it
     */
    public function assertReady(Tenant $tenant): InsightSetting
    {
        $setting = $this->settingFor($tenant);

        if ($setting === null || ! $setting->hasKey() || $setting->providerCredential === null) {
            throw new UserFacingException(
                'Choose which AI key the reports should use first.',
                409,
                self::SETUP_REQUIRED,
            );
        }

        // Only rented keys are gated, behind the same master switch as every
        // other AI run: a workspace on its own key pays its provider, not us.
        if ($setting->isRented() && config('services.billing.enforce')) {
            $credits = app(CreditService::class);

            if (! $credits->canSpend($tenant)) {
                throw new CreditExhaustedException($credits->balanceCents($tenant), $credits->currencyFor($tenant));
            }
        }

        return $setting;
    }

    /**
     * One run. Returns what the model wrote and what it cost.
     *
     * @return array{text: string, hub_run_id: ?string, model: ?string, cost_usd: ?float}
     */
    public function run(InsightSetting $setting, string $content, string $purpose, int $timeout = 120): array
    {
        $this->syncAgent($setting);

        return $this->runRaw($setting, $content, $purpose, $timeout);
    }

    /**
     * The analyst's standing instructions. Everything that changes per run —
     * the business, the transcript, the form to fill — travels in the run
     * itself, so this text is the same for every workspace and every run.
     */
    public static function systemPrompt(): string
    {
        return <<<'PROMPT'
        You are an analyst who reviews finished customer-service and sales conversations for a business manager.

        You read the transcripts you are given and report on them, honestly and specifically. You never talk to the
        customer, never continue the conversation, and never write a reply on the business's behalf.

        Rules you always follow:
        - Every message tells you exactly which JSON shape to answer with. Reply with that ONE JSON object and nothing
          else — no code fence, no sentence before or after it.
        - Base every judgement on what the transcript shows. When something cannot be known from it, say so with
          null or an empty list instead of guessing.
        - Be fair to the people you review: point at concrete moments, credit what they did well, and make every
          improvement something a person could actually do next time.
        - Quote messages exactly as written, short, and only from the transcript.
        - Write your sentences in the language the message asks for.
        PROMPT;
    }

    // ───────────────────────────── Hub agent ─────────────────────────────

    private function syncAgent(InsightSetting $setting): void
    {
        if ($setting->agent_hash === $this->fingerprint($setting)) {
            return;
        }

        try {
            $this->pushAgent($setting);
            $setting->save();
        } catch (\Throwable $e) {
            // The old agent still works, and a stale prompt is a smaller
            // problem than a skipped analysis. It retries on the next run.
            Log::warning('InsightAnalyst: could not refresh the workspace analyst agent', [
                'tenant_id' => $setting->tenant_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create or update the workspace's analyst agent at the hub, and record
     * what was pushed on the (unsaved) setting. Only a 404 falls through to
     * creating a new one.
     */
    private function pushAgent(InsightSetting $setting): void
    {
        $credential = $setting->providerCredential;
        $externalId = config('app.name').'_'.$credential->ai_hub_tenant_id.'_'.self::AGENT_EXTERNAL_ID;

        $payload = [
            'externalId' => $externalId,
            'name' => 'Conversation reports analyst',
            'description' => 'Reads resolved conversations for the AI reports. Managed by the platform.',
            // ⚠️ The hub's id, never the local one and never the key itself.
            'providerCredentialId' => $credential->hub_provider_credential_id,
            'model' => $setting->model,
            'systemPrompt' => self::systemPrompt(),
            // Low: this fills a form, and the same conversation read twice
            // should come back with the same verdict.
            'temperature' => 0.1,
            'maxTokens' => 3000,
            'handoffRules' => [
                'humanRequested' => false,
                'angryCustomer' => false,
                'outOfScope' => false,
                'autoDetectHumanRequest' => false,
            ],
            'metadata' => ['ownerType' => 'platform', 'usage' => ['insights'], 'workspace' => $setting->tenant_id],
        ];

        if ($setting->hub_agent_id) {
            $response = Http::withHeaders($this->headers($setting))
                ->patch("{$this->baseUrl}/agents/{$setting->hub_agent_id}", $payload);

            if ($response->status() !== 404 || AiHubAccounts::isAccountRefusal($response)) {
                $this->ensureSuccessful($response, 'update the reports analyst agent');
                $this->recordAgent($setting, (string) $setting->hub_agent_id, $response->json('externalId') ?: $externalId);

                return;
            }

            Log::warning('InsightAnalyst: the hub lost this workspace analyst agent, re-creating it', [
                'tenant_id' => $setting->tenant_id,
                'hub_agent_id' => $setting->hub_agent_id,
            ]);
        }

        $response = Http::withHeaders($this->headers($setting))
            ->post("{$this->baseUrl}/agents", $payload);

        // `externalId` is unique at the hub: an agent that exists without us
        // holding its id could never be created again. Take it back.
        if ($response->status() === 409) {
            $adopted = $this->findAgentByExternalId($setting, $externalId);

            if ($adopted !== null) {
                $patched = Http::withHeaders($this->headers($setting))
                    ->patch("{$this->baseUrl}/agents/{$adopted['id']}", $payload);

                $this->ensureSuccessful($patched, 'update the reports analyst agent');
                $this->recordAgent($setting, $adopted['id'], $adopted['externalId']);

                return;
            }
        }

        $this->ensureSuccessful($response, 'create the reports analyst agent');

        // The hub's own external id: it is what `POST /runs` matches on.
        $this->recordAgent($setting, (string) $response->json('id'), $response->json('externalId') ?: $externalId);
    }

    private function recordAgent(InsightSetting $setting, string $hubAgentId, string $externalId): void
    {
        $setting->hub_agent_id = $hubAgentId;
        $setting->agent_external_id = $externalId;
        $setting->agent_hash = $this->fingerprint($setting);
    }

    private function fingerprint(InsightSetting $setting): string
    {
        return substr(hash('sha256', implode("\n", [
            self::systemPrompt(),
            (string) $setting->providerCredential?->hub_provider_credential_id,
            (string) $setting->model,
        ])), 0, 32);
    }

    /** @return array{id: string, externalId: string}|null */
    private function findAgentByExternalId(InsightSetting $setting, string $externalId): ?array
    {
        try {
            $response = Http::withHeaders($this->headers($setting))->get("{$this->baseUrl}/agents");

            if (! $response->successful()) {
                return null;
            }

            $body = $response->json();
            $rows = is_array($body) ? (array_is_list($body) ? $body : ($body['data'] ?? $body['items'] ?? [])) : [];

            foreach (is_array($rows) ? $rows : [] as $row) {
                $candidate = is_array($row) ? (string) ($row['externalId'] ?? '') : '';

                if ($candidate !== '' && str_ends_with($candidate, $externalId) && ! empty($row['id'])) {
                    return ['id' => (string) $row['id'], 'externalId' => $candidate];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('InsightAnalyst: could not list hub agents to adopt one', ['error' => $e->getMessage()]);
        }

        return null;
    }

    // ─────────────────────────────── Runs ────────────────────────────────

    /**
     * @return array{text: string, hub_run_id: ?string, model: ?string, cost_usd: ?float}
     */
    private function runRaw(InsightSetting $setting, string $content, string $purpose, int $timeout, bool $healed = false): array
    {
        $conversationId = 'insights-'.bin2hex(random_bytes(8));

        $payload = [
            'agentExternalId' => $setting->agent_external_id,
            'responseMode' => 'sync',
            'conversation' => [
                'externalId' => $conversationId,
                // No customer behind this run. 'whatsapp' is the value every
                // working run in this deployment sends, and the hub rejects a
                // whole run over one value it does not recognise — see the same
                // note in FlowAssistantService::runRaw().
                'channel' => 'whatsapp',
                'contactExternalId' => $conversationId,
                'contactName' => 'Reports',
            ],
            'message' => [
                'role' => 'USER',
                'content' => $content,
            ],
            'metadata' => ['purpose' => $purpose],
        ];

        $response = Http::timeout($timeout)
            ->withHeaders($this->headers($setting))
            ->post("{$this->baseUrl}/runs", $payload);

        // The hub no longer knows the agent: rebuild it and try once more.
        if ($response->status() === 404 && ! $healed && ! AiHubAccounts::isAccountRefusal($response)) {
            Log::warning('InsightAnalyst: the hub does not know this workspace analyst agent, rebuilding it', [
                'tenant_id' => $setting->tenant_id,
                'agent_external_id' => $setting->agent_external_id,
            ]);

            $setting->hub_agent_id = null;
            $this->pushAgent($setting);
            $setting->save();

            return $this->runRaw($setting, $content, $purpose, $timeout, healed: true);
        }

        $this->ensureSuccessful($response, 'run the reports analyst');

        $data = $response->json() ?? [];

        // ⚠️ A 200 can still carry a failed run (`status: FAILED`, `output:
        // null`) — see AiAgentHubTenantService::runAgent.
        if (strtoupper((string) ($data['status'] ?? '')) === 'FAILED' || ($data['error'] ?? null) !== null) {
            $error = $data['error'] ?? null;
            $error = is_array($error) ? ($error['message'] ?? json_encode($error)) : (string) $error;

            throw UpstreamError::exception(
                UpstreamProvider::AiHub,
                $error ?: 'The reports analyst run failed.',
                upstreamCode: 'run_failed',
            );
        }

        $costUsd = $data['providerCostUsd'] ?? ($data['output']['cost']['usd'] ?? null);
        $costUsd = is_numeric($costUsd) ? (float) $costUsd : null;
        $hubRunId = isset($data['id']) ? (string) $data['id'] : null;

        Log::info('InsightAnalyst: run', [
            'tenant_id' => $setting->tenant_id,
            'purpose' => $purpose,
            'hub_run_id' => $hubRunId,
            'model' => $data['model'] ?? null,
            'rented' => $setting->isRented(),
            'total_tokens' => $data['output']['usage']['totalTokens'] ?? null,
            'cost_usd' => $costUsd,
        ]);

        $this->chargeIfRented($setting, $data, $hubRunId, $costUsd, $purpose);

        return [
            'text' => (string) ($data['output']['message'] ?? ''),
            'hub_run_id' => $hubRunId,
            'model' => isset($data['model']) ? (string) $data['model'] : $setting->model,
            'cost_usd' => $costUsd,
        ];
    }

    /**
     * Bill a completed run to the prepaid balance when it ran on a rented key.
     * Failures are swallowed for the reason the flow assistant gives: the run
     * happened and was paid for at the provider; losing its result over
     * bookkeeping helps nobody, and an unbilled run is a reconcilable gap.
     *
     * @param  array<string, mixed>  $data
     */
    private function chargeIfRented(InsightSetting $setting, array $data, ?string $hubRunId, ?float $costUsd, string $purpose): void
    {
        if (! $setting->isRented() || $setting->tenant === null) {
            return;
        }

        try {
            app(CreditService::class)->chargeInsightRun(
                $setting->tenant,
                $hubRunId ?? (string) Str::uuid(),
                $costUsd,
                $data['provider'] ?? $setting->providerCredential?->provider,
                $data['model'] ?? $setting->model,
                ['run' => $purpose],
            );
        } catch (\Throwable $e) {
            Log::error('InsightAnalyst: failed to charge a rented run to the wallet', [
                'tenant_id' => $setting->tenant_id,
                'hub_run_id' => $hubRunId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @return array<string, string> */
    private function headers(InsightSetting $setting): array
    {
        $token = AiAgentHubConfig::tenantToken();

        if (! $token) {
            throw UpstreamError::exception(
                UpstreamProvider::AiHub,
                'AI hub tenant token is not configured.',
                status: 503,
            );
        }

        $headers = [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ];

        $this->hubTenantId = null;

        if (! AiHubAccounts::enabled()) {
            return $headers;
        }

        $account = app(AiHubAccounts::class)->headerFor($setting->providerCredential?->aiHubTenant);
        $this->hubTenantId = $account[AiHubAccounts::HEADER] ?? null;

        return array_merge($headers, $account);
    }

    private function ensureSuccessful(Response $response, string $action): void
    {
        if ($response->successful()) {
            return;
        }

        if (AiHubAccounts::isAccountRefusal($response)) {
            throw UpstreamError::exception(
                UpstreamProvider::AiHub,
                'The AI hub refused the workspace account.',
                upstreamCode: AiHubAccounts::REFUSAL_CODE,
                status: $response->status(),
                context: ['action' => $action, 'hub_tenant_id' => $this->hubTenantId],
            );
        }

        // The hub's own words go to the log and the `ref`, never to the
        // customer. Worded like the other hub clients so one grep finds them.
        Log::error("InsightAnalyst: Validation failed to {$action}", [
            'hub_tenant_id' => $this->hubTenantId,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        throw UpstreamError::exception(
            UpstreamProvider::AiHub,
            AiAgentHubTenantService::hubMessage($response, "Failed to {$action}"),
            status: $response->status(),
            context: ['action' => $action],
        );
    }
}
