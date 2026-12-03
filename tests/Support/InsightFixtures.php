<?php

namespace Tests\Support;

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\AiHubProviderCredential;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InsightSetting;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiAgentHub\AiAgentHubConfig;
use App\Services\AiAgentHub\AiAgentHubService;
use App\Services\Insights\InsightAnalyst;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Shared setup for the AI reports suites — a class, not global Pest
 * functions, so each file runs on its own without name clashes.
 */
class InsightFixtures
{
    public static function owner(): User
    {
        $user = User::factory()->create();
        $tenant = Tenant::create(['user_id' => $user->id]);
        $user->forceFill(['tenant_id' => $tenant->id])->save();

        foreach (['insights.view', 'insights.manage'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $role = Role::findOrCreate('owner', 'web');
        $role->givePermissionTo(['insights.view', 'insights.manage']);
        $user->assignRole($role);

        return $user->fresh();
    }

    public static function setting(User $owner, array $overrides = []): InsightSetting
    {
        Setting::set(AiAgentHubConfig::KEY_TENANT_TOKEN, 'hub-tenant-token');
        $hubTenant = app(AiAgentHubService::class)->createTenant($owner->tenant);

        $credential = AiHubProviderCredential::create([
            'ai_hub_tenant_id' => $hubTenant->id,
            'hub_provider_credential_id' => 'hub-cred-'.uniqid(),
            'provider' => 'OPENAI',
            'name' => 'Minha chave',
            'status' => 'ACTIVE',
        ]);

        $setting = InsightSetting::create(array_merge([
            'tenant_id' => $owner->tenant_id,
            'enabled' => false,
            'ai_hub_provider_credential_id' => $credential->id,
            'model' => 'gpt-4o-mini',
            'hub_agent_id' => 'hub-analyst-1',
            'agent_external_id' => config('app.name').'_'.$hubTenant->id.'_insights_analyst',
            'business_description' => 'Planos de proxy',
            'average_ticket_cents' => 15000,
        ], $overrides));

        $analyst = app(InsightAnalyst::class);
        $fresh = $setting->fresh(['providerCredential', 'tenant']);
        $setting->forceFill([
            'agent_hash' => (fn () => $this->fingerprint($fresh))->call($analyst),
            'knowledge_hash' => (fn () => $this->knowledgeHash($fresh))->call($analyst),
        ])->save();

        return $setting->fresh(['providerCredential', 'tenant']);
    }

    public static function agent(User $owner, string $name = 'Ana'): User
    {
        $agent = User::factory()->create(['name' => $name]);
        $agent->forceFill(['tenant_id' => $owner->tenant_id])->save();

        return $agent->fresh();
    }

    public static function connection(User $owner, Channel $channel = Channel::WhatsappApiway): Connection
    {
        return Connection::firstOrCreate(
            ['tenant_id' => $owner->tenant_id, 'name' => $channel->value],
            ['channel' => $channel, 'status' => ConnectionStatus::Active, 'credentials' => []],
        );
    }

    /**
     * A conversation with the given messages, each [who, text, minutes after
     * the start]: who = customer | user id | 'ai:{agentId}'.
     *
     * @param  list<array{0: string|int, 1: string, 2?: int}>  $messages
     */
    public static function conversation(User $owner, array $messages, array $options = []): Conversation
    {
        $channel = $options['channel'] ?? Channel::WhatsappApiway;
        $start = $options['start'] ?? now()->subHours(3);
        $phone = $options['phone'] ?? (string) random_int(5511900000000, 5511999999999);

        $contact = $options['contact'] ?? Contact::create([
            'tenant_id' => $owner->tenant_id, 'channel' => $channel,
            'external_id' => $phone, 'name' => 'Cliente '.$phone, 'username' => $phone,
        ]);

        $conversation = Conversation::create([
            'contact_id' => $contact->id,
            'connection_id' => self::connection($owner, $channel)->id,
            'external_id' => $phone,
            'status' => $options['status'] ?? ConversationStatus::Active,
            'type' => $options['type'] ?? 'private',
        ]);

        foreach ($messages as [$who, $text, $minutes]) {
            $at = $start->copy()->addMinutes($minutes ?? 0);
            $message = $conversation->messages()->create([
                'sender_type' => $who === 'customer' ? SenderType::Incoming : SenderType::Outgoing,
                'message_type' => MessageType::Text,
                'body' => $text,
                'sent_by_user_id' => is_int($who) ? $who : null,
                'sent_by_ai_hub_agent_id' => is_string($who) && str_starts_with($who, 'ai:') ? (int) substr($who, 3) : null,
                'sent_at' => $at,
            ]);
            $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }

        if (isset($options['handoff_at'])) {
            $conversation->forceFill(['handoff_at' => $options['handoff_at'], 'handoff_reason' => 'customer_asked'])->saveQuietly();
        }

        return $conversation->fresh();
    }

    /**
     * The hub, answering every review with $review(conversationId, content)
     * and the report call with $report.
     */
    public static function fakeHub(callable $review, array $report = []): void
    {
        Http::fake([
            '*/agents*' => Http::response(['id' => 'hub-analyst-1', 'externalId' => 'x_insights_analyst']),
            '*/runs' => function (Request $request) use ($review, $report) {
                $content = (string) $request['message']['content'];

                if (str_starts_with($content, 'PERIOD REPORT')) {
                    $answer = $report;
                } else {
                    preg_match('/^Conversation (\d+)/m', $content, $m);
                    $answer = $review((int) ($m[1] ?? 0), $content);
                }

                return Http::response([
                    'id' => 'run-'.uniqid(), 'status' => 'COMPLETED', 'model' => 'gpt-4o-mini',
                    'output' => ['message' => is_string($answer) ? $answer : json_encode($answer),
                        'usage' => ['inputTokens' => 1000, 'cachedInputTokens' => 800, 'outputTokens' => 200]],
                    'providerCostUsd' => 0.001,
                ]);
            },
        ]);
    }

    /** A plain review: a lost sale, no issues. */
    public static function review(array $overrides = []): array
    {
        return array_replace([
            'customer_intent' => 'Comprar', 'conversation_type' => 'sale', 'outcome' => 'lost', 'lost_reason' => 'price',
            'estimated_value' => 100, 'value_source' => 'said_in_chat', 'resolved' => false,
            'customer_asked_for_human' => false, 'handoff_done' => false, 'issues' => [],
            'suggested_follow_up' => '', 'sentiment_at_end' => 'neutral', 'summary' => 'Resumo.',
            'confidence' => 'high', 'attendants' => [], 'customer' => [],
        ], $overrides);
    }
}
