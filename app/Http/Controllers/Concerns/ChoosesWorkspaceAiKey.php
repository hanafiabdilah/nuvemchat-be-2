<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\UpstreamServiceException;
use App\Http\Resources\AiHubProviderCredentialResource;
use App\Models\AiHubProviderCredential;
use App\Models\Tenant;
use App\Services\AiAgentHub\AiAgentHubService;
use App\Services\AiAgentHub\AiAgentHubTenantService;
use App\Services\AiAgentHub\AiHubFieldErrors;
use App\Services\AiTokens\AiTokenPool;
use App\Services\AiTokens\AiTokenRentalService;
use App\Services\AiTokens\KnownModelPrices;
use App\Services\Credits\CreditPricing;
use App\Services\Credits\CreditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Choosing which AI key one of the workspace's platform-managed agents runs on
 * — the flow assistant, the conversation reports analyst.
 *
 * Three ways in, the same three the AI agent form offers: a key the workspace
 * already registered, a key pasted on the spot (registered on the way, then
 * listed with the others), or a key rented from the platform. Renting happens
 * server-side so it works without the AI agent permissions; it is idempotent
 * per provider, so choosing a rented model again never mints a second rental.
 *
 * One copy of these rules for every surface that asks the question, so the
 * screens cannot drift into offering different keys or refusing for different
 * reasons.
 */
trait ChoosesWorkspaceAiKey
{
    /** @return array<string, mixed> */
    protected function aiKeyRules(): array
    {
        return [
            'mode' => ['required', Rule::in(['own', 'rented'])],
            'model' => ['required', 'string', 'max:100'],
            'provider_credential_id' => ['nullable', 'integer'],
            'provider' => ['nullable', 'string', 'max:50'],
            'api_key' => ['nullable', 'string', 'max:512'],
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The credential the validated choice points at, renting or registering
     * it when that is what was asked for.
     *
     * @param  array<string, mixed>  $validated  checked against aiKeyRules()
     *
     * @throws ValidationException
     */
    protected function resolveAiKeyCredential(Tenant $tenant, array $validated, string $defaultKeyName): AiHubProviderCredential
    {
        $model = trim((string) $validated['model']);
        $provider = strtoupper((string) ($validated['provider'] ?? ''));

        if ($validated['mode'] === 'rented') {
            if (! in_array($provider, $this->rentableAiProviders($tenant), true)) {
                throw ValidationException::withMessages([
                    'provider' => 'This provider cannot be rented right now. Use your own key, or pick another model.',
                ]);
            }

            $rentals = app(AiTokenRentalService::class);

            try {
                return $rentals->ensureUsable($rentals->rent($tenant, $provider));
            } catch (UpstreamServiceException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                // The pool ran dry between the list and the click: a stock
                // problem with an action behind it, worded as
                // TokenRentalController words it.
                Log::warning('AI key choice: token rental refused', [
                    'tenant_id' => $tenant->id,
                    'provider' => $provider,
                    'error' => $e->getMessage(),
                ]);

                throw ValidationException::withMessages([
                    'provider' => 'Não há tokens desta plataforma disponíveis para aluguel no momento. Tente novamente mais tarde.',
                ]);
            }
        }

        if (filled($validated['api_key'] ?? null)) {
            if (! in_array($provider, KnownModelPrices::providers(), true)) {
                throw ValidationException::withMessages(['provider' => 'Choose the provider this key belongs to.']);
            }

            return AiHubFieldErrors::guard(
                fn () => app(AiAgentHubTenantService::class)->createProviderCredential(app(AiAgentHubService::class)->createTenant($tenant), [
                    'provider' => $provider,
                    'name' => trim((string) ($validated['name'] ?? '')) ?: $defaultKeyName,
                    'apiKey' => trim((string) $validated['api_key']),
                    'defaultModel' => $model,
                ]),
                AiHubFieldErrors::CREDENTIAL,
                ['apiKey' => 'api_key', 'defaultModel' => 'model'],
            );
        }

        $credential = $this->ownAiCredentials($tenant)
            ->firstWhere('id', (int) ($validated['provider_credential_id'] ?? 0));

        if ($credential === null) {
            throw ValidationException::withMessages([
                'provider_credential_id' => 'Choose one of your keys, or add a new one.',
            ]);
        }

        return $credential;
    }

    /**
     * Everything the key setup needs to draw itself: what is chosen now, the
     * workspace's own keys, and what can be rented and at what price.
     *
     * @return array<string, mixed>
     */
    protected function aiKeyChoicePayload(
        Tenant $tenant,
        bool $configured,
        ?AiHubProviderCredential $credential,
        ?string $model,
        string $defaultModel,
    ): array {
        // Renting or pasting a key may have opened the workspace's AI hub scope
        // during this request, after an earlier read cached its absence.
        $tenant->unsetRelation('aiHubTenant');

        $credits = app(CreditService::class);
        $configured = $configured && $credential !== null;
        $currency = $credits->currencyFor($tenant);
        $rentable = $this->rentableAiProviders($tenant);

        return [
            'configured' => $configured,
            'mode' => $configured ? ($credential->isRented() ? 'rented' : 'own') : null,
            'model' => $configured ? $model : null,
            'credential' => $configured ? new AiHubProviderCredentialResource($credential) : null,
            'default_model' => $defaultModel,
            // Own keys: the agent-capable providers we know, and their models
            // for the picker. The list is the whole choice — no typed ids.
            'providers' => KnownModelPrices::providers(),
            'models' => array_map(fn (array $row) => [
                'provider' => $row['provider'],
                'id' => $row['id'],
                'name' => $row['name'],
            ], KnownModelPrices::all()),
            'credentials' => AiHubProviderCredentialResource::collection($this->ownAiCredentials($tenant)),
            'rental' => [
                'enabled' => (bool) config('ai.credits.enabled', true),
                'available_providers' => $rentable,
                'models' => CreditPricing::rentableModels($rentable, $currency),
                'balance_cents' => $credits->balanceCents($tenant),
            ],
        ];
    }

    /**
     * The workspace's own keys that can power an agent — never a rented one
     * (that is the other mode) and never an audio-only provider, which the hub
     * refuses as an agent's brain.
     *
     * @return Collection<int, AiHubProviderCredential>
     */
    protected function ownAiCredentials(Tenant $tenant): Collection
    {
        $aiHubTenant = $tenant->aiHubTenant;

        if ($aiHubTenant === null) {
            return collect();
        }

        return $aiHubTenant->providerCredentials()
            ->owned()
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn (AiHubProviderCredential $c) => in_array(strtoupper((string) $c->provider), KnownModelPrices::providers(), true))
            ->values();
    }

    /**
     * Providers the workspace could rent today, plus the ones it already does
     * — the rule TokenRentalController follows, so a pool key that has since
     * filled up does not make the current choice vanish.
     *
     * @return list<string>
     */
    protected function rentableAiProviders(Tenant $tenant): array
    {
        if (! config('ai.credits.enabled', true)) {
            return [];
        }

        $providers = array_merge(
            app(AiTokenPool::class)->availableProviders(),
            app(AiTokenRentalService::class)->rentals($tenant)->pluck('provider')->all(),
        );

        return array_values(array_filter(
            array_unique(array_map('strtoupper', $providers)),
            fn (string $provider) => in_array($provider, KnownModelPrices::providers(), true),
        ));
    }
}
