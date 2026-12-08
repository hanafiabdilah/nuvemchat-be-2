<?php

namespace App\Http\Controllers\Api;

use App\Enums\Billing\Addon;
use App\Enums\Billing\Quota;
use App\Services\Billing\SubscriptionAddons;
use App\Enums\Connection\Channel;
use App\Enums\Connection\ContactVisibility;
use App\Enums\Connection\HumanAvailability;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Connection\SyncStatus;
use App\Events\ConnectionUpdated;
use App\Exceptions\Apiway\NumberPreparingException;
use App\Exceptions\ConnectionException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConnectionResource;
use App\Jobs\SyncEmailInbox;
use App\Models\AiHubAgent;
use App\Models\Connection;
use App\Models\Conversation;
use App\Services\Billing\SubscriptionGate;
use App\Services\BusinessHours;
use App\Services\ServiceHours\ServiceHourSchedules;
use App\Services\HumanAvailabilityGate;
use App\Services\Connection\Channels\EmailChannel;
use App\Services\Connection\ConnectionActivity;
use App\Services\Connection\ConnectionService;
use App\Services\Connection\Meta\FacebookConfig;
use App\Services\Connection\Meta\InstagramConfig;
use App\Services\Connection\TikTok\TikTokAuthClient;
use App\Services\Connection\WhatsApp\WhatsappBusinessProfileService;
use App\Services\Connection\WhatsApp\WhatsappNumberMigrationService;
use App\Services\Email\EmailInboxSynchronizer;
use App\Services\Social\SocialFeatures;
use App\Services\Webhook\ExternalAutomationReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConnectionController extends Controller
{
    public function __construct(
        protected ConnectionService $connectionService,
    ) {
        //
    }

    public function index()
    {
        $user = request()->user();

        // "Last activity" for the list column. Read off conversations rather
        // than messages: `last_message_at` is already maintained by the
        // Message::created hook, and conversations.connection_id is indexed —
        // so this stays a keyed lookup instead of a MAX() over every message
        // the tenant ever exchanged.
        $lastActivity = Conversation::query()
            ->selectRaw('MAX(last_message_at)')
            ->whereColumn('conversations.connection_id', 'connections.id');

        // Owner gets all connections, agents get only assigned connections
        if ($user->hasRole('owner')) {
            $connections = $user->tenant->connections()
                ->select('connections.*')
                ->addSelect(['last_activity_at' => $lastActivity])
                ->orderBy('connections.created_at', 'DESC')
                ->get();
        } else {
            // Agent: only get connections they have access to
            $connections = $user->connections()
                ->where('tenant_id', $user->tenant_id)
                ->select('connections.*')
                ->addSelect(['last_activity_at' => $lastActivity])
                ->orderBy('connections.created_at', 'DESC')
                ->get();
        }

        return response()->json([
            'data' => $connections->toResourceCollection(ConnectionResource::class),
        ]);
    }

    /**
     * Non-secret Meta identifiers the browser needs to open the Facebook SDK
     * dialogs. Both already travel inside the OAuth URL the user is sent to,
     * so neither is a secret — the point is that they come from the Back
     * Office settings instead of a build-time .env, so pointing the product at
     * a different Meta app no longer requires rebuilding the frontend (and can
     * no longer silently disagree with what the backend uses).
     */
    public function metaConfig()
    {
        return response()->json([
            'facebook' => [
                'app_id' => FacebookConfig::appId(),
                'config_id' => FacebookConfig::configId(),
                'graph_version' => FacebookConfig::graphVersion(),
            ],
        ]);
    }

    public function metrics(Request $request)
    {
        $tenant = $request->user()->tenant;

        $instanceIds = $tenant->connections()
            ->where('channel', Channel::WhatsappApiway->value)
            ->get()
            ->map(function (Connection $connection) {
                return $connection->credentials['instance_id'] ?? null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        $metrics = app(\App\Services\Connection\Proxy\ApiwayMetricsService::class)
            ->todayForInstances($instanceIds);

        return response()->json([
            'data' => [
                'sentToday' => $metrics['sentToday'],
                'receivedToday' => $metrics['receivedToday'],
            ],
        ]);
    }

    /**
     * Health numbers for one connection — the detail drawer's health card.
     * Read entirely out of `messages`; see ConnectionActivity for what that
     * does and does not make knowable.
     */
    public function activity(int $id, Request $request)
    {
        $connection = $this->accessibleConnection($id);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.ConnectionActivity::MAX_DAYS],
            // Minutes east of UTC, as the browser reports it, so "per day"
            // buckets on the viewer's calendar rather than on UTC's.
            'timezone_offset' => ['nullable', 'integer', 'min:-840', 'max:840'],
        ]);

        $activity = new ConnectionActivity(
            $connection,
            (int) ($validated['days'] ?? ConnectionActivity::DEFAULT_DAYS),
            (int) ($validated['timezone_offset'] ?? 0) * 60,
        );

        return response()->json(['data' => $activity->build()]);
    }

    /**
     * Copy a connection's *settings* into a new, unconnected one.
     *
     * Credentials are deliberately not copied: they identify one WhatsApp
     * number, one Page, one mailbox. Two connections sharing them would both
     * receive the same webhooks and each overwrite the other's threads. The
     * copy therefore lands Inactive and goes through Connect like any new one —
     * what is saved is the part that takes time to redo (flow, colour,
     * automated messages, service hours).
     */
    public function duplicate(int $id, Request $request)
    {
        $connection = $this->accessibleConnection($id);
        $tenant = $request->user()->tenant;

        if (! app(SubscriptionGate::class)->canAddConnection($tenant, $connection->channel)) {
            return $this->connectionQuotaReached($connection->channel);
        }

        $copy = $tenant->connections()->create([
            'channel' => $connection->channel,
            'name' => $this->copyName($connection, $tenant),
            'color' => $connection->color,
            'flow_id' => $connection->flow_id,
            'status' => ConnectionStatus::Inactive,
            'accept_message' => $connection->accept_message,
            'closing_message' => $connection->closing_message,
            'call_busy_message' => $connection->call_busy_message,
            'call_recording' => (bool) $connection->call_recording,
            'call_recording_notice' => $connection->call_recording_notice,
            'return_to_last_agent' => $connection->return_to_last_agent,
            'return_to_last_agent_minutes' => $connection->return_to_last_agent_minutes,
            'return_to_last_agent_require_online' => $connection->requiresOnlineAgentToReturn(),
            'ignored_button_prefixes' => $connection->ignoredButtonPrefixes() ?: null,
            'service_hours' => $connection->service_hours,
            // The copy follows the same library schedule as the original.
            'service_hour_schedule_id' => $connection->service_hour_schedule_id,
            'human_availability' => $connection->humanAvailability()->value,
            'ai_suggest_agent_id' => $connection->ai_suggest_agent_id,
            'contact_visibility' => ($connection->contact_visibility ?? ContactVisibility::Team)->value,
        ]);

        return response()->json([
            'message' => 'Connection duplicated successfully',
            'data' => $copy->toResource(ConnectionResource::class),
        ], 201);
    }

    /**
     * "Name (2)", "Name (3)" … — the suffix counts up past whatever copies
     * already exist so duplicating twice does not produce two identical rows,
     * which is the one thing that makes a connection list unusable.
     */
    private function copyName(Connection $connection, $tenant): string
    {
        $base = preg_replace('/\s\(\d+\)$/', '', $connection->name);
        $taken = $tenant->connections()->pluck('name')->all();

        for ($n = 2; $n < 100; $n++) {
            $candidate = mb_substr($base, 0, 90)." ({$n})";

            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }

        return mb_substr($base, 0, 90).' ('.uniqid().')';
    }

    /**
     * A connection of this tenant that the caller may actually see. Agents hold
     * a `connection_user` row per connection; owners hold none and reach all.
     */
    private function accessibleConnection(int $id): Connection
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        abort_unless(request()->user()->canAccessConnection($connection->id), 403);

        return $connection;
    }

    /**
     * The plan's limit for this kind of connection is full.
     *
     * `quota` names the limit that was hit, so the dashboard can say which —
     * "you are at your WhatsApp limit" is a different conversation from "you
     * are out of room for Instagram".
     */
    private function connectionQuotaReached(Channel $channel): JsonResponse
    {
        $quota = $channel->connectionQuota();

        return response()->json([
            'message' => $quota === Quota::MaxWhatsappConnections
                ? 'You have reached the maximum number of WhatsApp connections for your plan.'
                : 'You have reached the maximum number of non-WhatsApp connections for your plan.',
            'code' => 'quota_exceeded',
            'quota' => $quota->value,
            // Whether an extra WhatsApp number can be bought instead.
            'addon_available' => $quota === Quota::MaxWhatsappConnections
                && app(SubscriptionAddons::class)->canBuy(request()->user()->tenant, Addon::WhatsappConnection),
        ], 422);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'channel' => ['required', Rule::enum(Channel::class)],
            'name' => ['required', 'string', 'max:100'],
            'color' => ['nullable', 'hex_color', 'max:7'],
            // ⚠️ Scoped to the caller's workspace. Unscoped, a tenant could
            // point their own connection at somebody else's flow and run it:
            // every message node in it would be delivered to their inbox (so
            // the whole script reads out), its payment node would raise real
            // charges on the other workspace's gateway, and its AI and HTTP
            // nodes would run on their behalf. FlowExecutor::startFlow() loads
            // the flow straight off connections.flow_id and never asked whose
            // it was.
            'flow_id' => [
                'nullable',
                Rule::exists('flows', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
        ]);

        $tenant = $request->user()->tenant;
        $channel = Channel::from($validated['channel']);

        // TikTok waits on TikTok's app review (config/social.php). A connection
        // made now could never be authorised.
        if ($channel === Channel::TikTok && ! SocialFeatures::enabled(SocialFeatures::TIKTOK)) {
            return SocialFeatures::refusal(SocialFeatures::TIKTOK);
        }

        // ⚠️ API Way channels are deliberately NOT gated on the `whatsapp_api`
        // plan feature. An instance is bought, not granted: the feature turns
        // on BY owning one, so refusing the channel to a plan that lacks it
        // refused the customer at the only door that leads to buying it. The
        // real gate is further along and unchanged — linking is scoped to
        // instances this tenant actually owns, so a connection made without one
        // simply has nothing to attach to.
        if (! app(SubscriptionGate::class)->canAddConnection($tenant, $channel)) {
            return $this->connectionQuotaReached($channel);
        }

        $connection = $tenant->connections()->create($validated);

        return response()->json([
            'message' => 'Connection created successfully',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 201);
    }

    /**
     * Fetch the WhatsApp Cloud API business profile for this connection.
     */
    public function businessProfile(int $id, WhatsappBusinessProfileService $service)
    {
        $connection = $this->whatsappOfficialConnection($id);

        return response()->json([
            'data' => $service->get($connection),
        ]);
    }

    /**
     * Update the WhatsApp business profile's text fields.
     */
    public function updateBusinessProfile(int $id, Request $request, WhatsappBusinessProfileService $service)
    {
        $connection = $this->whatsappOfficialConnection($id);

        $validated = $request->validate([
            'about' => ['nullable', 'string', 'max:139'],
            'description' => ['nullable', 'string', 'max:512'],
            'address' => ['nullable', 'string', 'max:256'],
            'email' => ['nullable', 'email', 'max:128'],
            'vertical' => ['nullable', 'string', 'max:64'],
            'websites' => ['nullable', 'array', 'max:2'],
            'websites.*' => ['string', 'url', 'max:256'],
        ]);

        return response()->json([
            'data' => $service->update($connection, $validated),
        ]);
    }

    /**
     * Resolve a tenant-scoped connection and assert it is WhatsApp Official.
     */
    private function whatsappOfficialConnection(int $id, string $what = 'Business profile'): Connection
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::WhatsappOfficial) {
            abort(422, "{$what} is only available for WhatsApp Official connections");
        }

        return $connection;
    }

    /* ------------------------------------------------------------------
     | Migrating a number in from another BSP
     |
     | Meta's programmatic route, driven from our own UI so each step reports
     | its own error: claim the number onto our WABA, have Meta send a code to
     | it, verify, register. The alternative — asking the business to type the
     | number inside Embedded Signup's own window — works, but is invisible:
     | nothing is listed, no step is named, and a failure is indistinguishable
     | from someone closing the popup.
     |
     | Progress lives in `credentials.pending_migration` so a browser refresh
     | between the code being sent and being typed does not strand a number
     | that has already been claimed.
     * ------------------------------------------------------------------ */

    /** Step 1 — claim the number onto this connection's WABA. */
    public function migrateNumber(int $id, Request $request, WhatsappNumberMigrationService $service)
    {
        $connection = $this->whatsappOfficialConnection($id, 'Number migration');

        $validated = $request->validate([
            // Digits only: Meta takes the country code and the national number
            // separately, and a pasted "+55 (11) …" is the most likely input.
            'cc' => ['required', 'string', 'regex:/^\d{1,4}$/'],
            'phone_number' => ['required', 'string', 'regex:/^\d{4,15}$/'],
            'verified_name' => ['required', 'string', 'max:100'],
        ]);

        try {
            $claim = $service->claimNumber(
                $connection,
                $validated['cc'],
                $validated['phone_number'],
                $validated['verified_name'],
            );
        } catch (\Throwable $th) {
            return $this->migrationError($th);
        }

        $this->rememberMigration($connection, [
            'phone_number_id' => $claim['phone_number_id'],
            'cc' => $validated['cc'],
            'phone_number' => $validated['phone_number'],
            'verified_name' => $validated['verified_name'],
            'claimed_at' => now()->toIso8601String(),
        ]);

        return response()->json([
            'message' => 'Number claimed. Send the verification code next.',
            'data' => ['phone_number_id' => $claim['phone_number_id']],
        ]);
    }

    /** Step 2 — ask Meta to send the verification code to the number. */
    public function migrationRequestCode(int $id, Request $request, WhatsappNumberMigrationService $service)
    {
        $connection = $this->whatsappOfficialConnection($id, 'Number migration');

        $validated = $request->validate([
            'code_method' => ['required', Rule::in(WhatsappNumberMigrationService::CODE_METHODS)],
            'language' => ['nullable', 'string', 'max:10'],
        ]);

        $pending = $this->pendingMigration($connection);

        try {
            $service->requestCode(
                $connection,
                $pending['phone_number_id'],
                $validated['code_method'],
                $validated['language'] ?? 'en_US',
            );
        } catch (\Throwable $th) {
            return $this->migrationError($th);
        }

        return response()->json(['message' => 'Verification code sent.']);
    }

    /**
     * Step 3 + 4 — verify the code, register the number, and finish the
     * connection.
     *
     * The last two are one request on purpose: between them the number is
     * verified but unusable, and there is nothing the operator could decide in
     * that gap. Registration failing on its own is still reported separately,
     * because its fix (two-step verification at the old provider) is different
     * from a wrong code.
     */
    public function migrationVerifyCode(int $id, Request $request, WhatsappNumberMigrationService $service)
    {
        $connection = $this->whatsappOfficialConnection($id, 'Number migration');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16'],
        ]);

        $pending = $this->pendingMigration($connection);
        $credentials = $connection->credentials ?? [];
        $phoneNumberId = $pending['phone_number_id'];

        try {
            $service->verifyCode($connection, $phoneNumberId, $validated['code']);

            // Reuse the PIN we already hold for this connection when there is
            // one — a number that comes back to us later must be re-registered
            // with the same value.
            $pin = $credentials['pin'] ?? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $service->register($connection, $phoneNumberId, $pin);

            $details = $service->phoneDetails($connection, $phoneNumberId);

            // Goes through the normal connect path so the number gets the same
            // duplicate check, webhook subscription and Active status as any
            // other WhatsApp connection — a migrated number is not a special
            // kind of connection once it is here.
            $this->connectionService->connect($connection, [
                'access_token' => $credentials['access_token'],
                'business_account_id' => $credentials['business_account_id'],
                'phone_number_id' => $phoneNumberId,
                'display_phone_number' => $details['display_phone_number'] ?? null,
                'verified_name' => $details['verified_name'] ?? $pending['verified_name'],
                'quality_rating' => $details['quality_rating'] ?? null,
                'platform_type' => $details['platform_type'] ?? null,
                'pin' => $pin,
                'fb_user_id' => $credentials['fb_user_id'] ?? null,
                'token_type' => $credentials['token_type'] ?? 'SYSTEM_USER',
                'is_coexistence' => false,
                'migrated_from_bsp' => true,
                'migrated_at' => now()->toIso8601String(),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (\Throwable $th) {
            return $this->migrationError($th);
        }

        $this->rememberMigration($connection, null);
        $connection->refresh();
        broadcast(new ConnectionUpdated($connection));

        Log::info('WhatsApp number migrated from another BSP', [
            'connection_id' => $connection->id,
            'phone_number_id' => $phoneNumberId,
        ]);

        return response()->json([
            'message' => 'Number migrated successfully.',
            'data' => $connection->toResource(ConnectionResource::class),
        ]);
    }

    /**
     * @return array{phone_number_id: string, cc: string, phone_number: string, verified_name: string}
     */
    private function pendingMigration(Connection $connection): array
    {
        $pending = ($connection->credentials ?? [])['pending_migration'] ?? null;

        if (! is_array($pending) || empty($pending['phone_number_id'])) {
            abort(422, 'Start the migration by submitting the phone number first.');
        }

        return $pending;
    }

    /** Write (or clear) the in-progress migration without touching the rest. */
    private function rememberMigration(Connection $connection, ?array $pending): void
    {
        $credentials = $connection->credentials ?? [];

        if ($pending === null) {
            unset($credentials['pending_migration']);
        } else {
            $credentials['pending_migration'] = $pending;
        }

        $connection->forceFill(['credentials' => $credentials])->save();
    }

    /**
     * WhatsappNumberMigrationService phrases its RuntimeExceptions for the
     * person who has to act — its own hints first, a translation of Meta's
     * refusal otherwise — so those pass through. 422 rather than 500: every one
     * of them is something the business fixes and retries, not an outage.
     *
     * Anything else landing here is unclassified (a transport failure, a bug),
     * and its text was written for a stack trace.
     */
    private function migrationError(\Throwable $th)
    {
        if (! $th instanceof \RuntimeException) {
            Log::error('Number migration failed', [
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível concluir esta etapa da migração agora. Tente novamente em instantes.',
            ], 502);
        }

        return response()->json(['message' => $th->getMessage()], 422);
    }

    public function update(int $id, Request $request)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        // Trimmed before validation so " rnw: " and a trailing blank row from
        // the form are judged as what will be stored.
        if (is_array($request->input('ignored_button_prefixes'))) {
            $request->merge([
                'ignored_button_prefixes' => ExternalAutomationReply::normalizePrefixes($request->input('ignored_button_prefixes')),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'color' => ['nullable', 'hex_color', 'max:7'],
            // ⚠️ Scoped to the caller's workspace. Unscoped, a tenant could
            // point their own connection at somebody else's flow and run it:
            // every message node in it would be delivered to their inbox (so
            // the whole script reads out), its payment node would raise real
            // charges on the other workspace's gateway, and its AI and HTTP
            // nodes would run on their behalf. FlowExecutor::startFlow() loads
            // the flow straight off connections.flow_id and never asked whose
            // it was.
            'flow_id' => [
                'nullable',
                Rule::exists('flows', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
            // Both `sometimes`: a client that predates the setting must not
            // switch it off by omitting it.
            'return_to_last_agent' => ['sometimes', 'boolean'],
            // A day is the ceiling on purpose — past that it stops being "the
            // same visit" and becomes a routing rule nobody remembers writing.
            'return_to_last_agent_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            // Off = the thread goes back to its agent even when they are away.
            'return_to_last_agent_require_online' => ['sometimes', 'boolean'],
            // Taps on buttons another system sent on this number (see
            // ExternalAutomationReply). Only the Cloud API handler reads it, so
            // anywhere else it would be a setting that silently does nothing.
            'ignored_button_prefixes' => [
                'sometimes',
                'nullable',
                'array',
                'max:'.ExternalAutomationReply::MAX_PREFIXES,
                Rule::prohibitedIf($connection->channel !== Channel::WhatsappOfficial),
            ],
            'ignored_button_prefixes.*' => [
                'string',
                'min:'.ExternalAutomationReply::MIN_PREFIX_LENGTH,
                'max:'.ExternalAutomationReply::MAX_PREFIX_LENGTH,
            ],
            // Who on this number sees its contacts (ContactAccess). E-mail is
            // a shared inbox where nobody is assigned a conversation, so
            // "the ones you handled" would be nobody's.
            'contact_visibility' => [
                'sometimes',
                Rule::enum(ContactVisibility::class),
                Rule::prohibitedIf($connection->channel === Channel::Email),
            ],
        ]);

        if (array_key_exists('ignored_button_prefixes', $validated)) {
            $validated['ignored_button_prefixes'] = $validated['ignored_button_prefixes'] ?: null;
        }

        $connection->update($validated);

        broadcast(new ConnectionUpdated($connection));

        return response()->json([
            'message' => 'Connection updated successfully',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 200);
    }

    /**
     * Update the stored credentials of an email connection (host, port, security,
     * address or password) without having to disconnect and reconnect the mailbox —
     * a disconnect wipes `credentials`, which would strand the inbox mid-sync.
     *
     * Email only: every other channel gets its credentials from an OAuth callback or
     * from the provider, so there is nothing here for a user to hand-edit.
     */
    public function updateCredentials(int $id, Request $request, EmailChannel $channel)
    {
        $connection = $request->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::Email) {
            return response()->json([
                'message' => 'Credentials can only be edited on email connections.',
            ], 422);
        }

        // Password is optional on update: blank keeps the one already on file.
        $request->validate([
            ...EmailChannel::rules(),
            'password' => ['nullable', 'string'],
        ]);

        try {
            $channel->updateCredentials($connection, $request->all());

            return response()->json([
                'message' => 'Credentials updated successfully',
                'data' => $connection->fresh()->toResource(ConnectionResource::class),
            ]);
        } catch (ValidationException $th) {
            throw $th;
        } catch (ConnectionException $th) {
            $status = $th->getHttpStatusCode();
            // A mailbox rejecting the login must not read as "your session expired":
            // the SPA logs the user out on any 401 (same guard as connect()).
            $status = in_array($status, [401, 419], true) ? 502 : $status;

            return response()->json(['message' => $th->getMessage()], $status);
        } finally {
            broadcast(new ConnectionUpdated($connection->fresh()));
        }
    }

    public function connect(int $id, Request $request)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel === Channel::Email) {
            $request->validate(EmailChannel::rules());
        }

        try {
            $this->connectionService->connect($connection, $request->all());

            return response()->json([
                'message' => 'Running connection successfully',
                'data' => $connection->toResource(ConnectionResource::class),
            ], 200);
        } catch (ValidationException $th) {
            throw $th;
        } catch (NumberPreparingException $th) {
            // Not an error: the number behind a WhatsApp via API Way connection
            // is still being made. The wizard keeps waiting and asks again.
            return response()->json([
                'message' => $th->getMessage(),
                'code' => NumberPreparingException::CODE,
                'data' => $connection->fresh()->toResource(ConnectionResource::class),
            ], 202);
        } catch (ConnectionException $th) {
            $status = $th->getHttpStatusCode();
            $message = $th->getMessage();
            if (in_array($status, [401, 419], true)) {
                // Never forward an upstream/provider auth failure as 401 — the SPA logs
                // the user out on any 401. Surface it as a gateway error instead.
                $status = 502;
                $message = 'Nao foi possivel conectar a instancia junto ao provedor. Verifique a configuracao da integracao.';
            }

            return response()->json(['message' => $message], $status);
        } catch (\Throwable $th) {
            // Anything that is not a ConnectionException lands here, and until
            // this logged, it landed here silently: a bare 500 with nothing in
            // the log to say which call failed or why.
            Log::error('Failed to run connection', [
                'connection_id' => $connection->id,
                'channel' => $connection->channel->value,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to run connection',
            ], 500);
        } finally {
            broadcast(new ConnectionUpdated($connection));
        }
    }

    public function checkStatus(int $id)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        try {
            $this->connectionService->checkStatus($connection);

            return response()->json([
                'message' => 'Status checked successfully',
                'data' => $connection->toResource(ConnectionResource::class),
            ], 200);
        } catch (ConnectionException $th) {
            $status = $th->getHttpStatusCode();
            $message = $th->getMessage();
            if (in_array($status, [401, 419], true)) {
                // Never forward an upstream/provider auth failure as 401 — the SPA logs
                // the user out on any 401. Surface it as a gateway error instead.
                $status = 502;
                $message = 'Nao foi possivel conectar a instancia junto ao provedor. Verifique a configuracao da integracao.';
            }

            return response()->json(['message' => $message], $status);
        } catch (\Throwable $th) {
            Log::error('Failed to check connection', [
                'connection_id' => $connection->id,
                'channel' => $connection->channel->value,
                'exception' => $th::class,
                'error' => $th->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to check connection',
            ], 500);
        } finally {
            broadcast(new ConnectionUpdated($connection));
        }
    }

    /**
     * Queue an inbound-mail pull for an email connection.
     *
     * Marks the connection 'syncing' and broadcasts before returning so the
     * SPA reflects the state immediately, rather than looking idle until a
     * worker happens to pick the job up.
     */
    public function syncInbox(int $id, EmailInboxSynchronizer $synchronizer)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::Email) {
            return response()->json([
                'message' => 'Apenas conexoes de e-mail podem ser sincronizadas.',
            ], 422);
        }

        if ($connection->status !== ConnectionStatus::Active) {
            return response()->json([
                'message' => 'Conecte a caixa de e-mail antes de sincronizar.',
            ], 422);
        }

        // Already running: report success so a double-click is harmless.
        if ($synchronizer->isSyncing($connection)) {
            return response()->json([
                'message' => 'Sincronizacao ja em andamento.',
                'data' => $connection->toResource(ConnectionResource::class),
            ], 200);
        }

        $connection->forceFill([
            'sync_status' => SyncStatus::Syncing,
            'sync_error' => null,
            'sync_started_at' => now(),
        ])->save();

        broadcast(new ConnectionUpdated($connection));

        SyncEmailInbox::dispatch($connection->id);

        return response()->json([
            'message' => 'Sincronizacao iniciada.',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 202);
    }

    public function disconnect(int $id)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        try {
            $this->connectionService->disconnect($connection);

            return response()->json([
                'message' => 'Connection disconnected successfully',
                'data' => $connection->toResource(ConnectionResource::class),
            ], 200);
        } catch (ConnectionException $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], $th->getHttpStatusCode());
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Failed to disconnect connection',
            ], 500);
        } finally {
            broadcast(new ConnectionUpdated($connection));
        }
    }

    public function destroy(int $id)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        try {
            $this->connectionService->delete($connection);

            return response()->json([
                'message' => 'Connection deleted successfully',
            ], 200);
        } catch (ConnectionException $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], $th->getHttpStatusCode());
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Failed to delete connection',
            ], 500);
        }
    }

    public function oauth(int $id, Request $request)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel === Channel::TikTok && ! SocialFeatures::enabled(SocialFeatures::TIKTOK)) {
            return SocialFeatures::refusal(SocialFeatures::TIKTOK);
        }

        // With neither direct messages nor posts switched on in the Back
        // Office, TikTok would only hand over the profile: a connection that
        // looks done and does nothing.
        if ($connection->channel === Channel::TikTok && ! TikTokAuthClient::hasAnythingToRequest()) {
            return response()->json([
                'message' => 'TikTok is not available on this platform yet.',
                'code' => 'tiktok_not_configured',
            ], 422);
        }

        // Instagram, Messenger and TikTok use OAuth URL generation (WhatsApp uses embedded signup in frontend)
        $oauthUrl = match ($connection->channel) {
            Channel::Instagram => $this->instagramOauth($connection),
            Channel::Messenger => $this->messengerOauth($connection),
            Channel::TikTok => $this->tiktokOauth($connection),
            default => null,
        };

        if ($oauthUrl === null) {
            return response()->json([
                'message' => 'This connection does not support OAuth URL generation',
            ], 400);
        }

        Log::info('Generated OAuth URL', [
            'connection_id' => $connection->id,
            'channel' => $connection->channel->value,
            'oauth_url' => $oauthUrl,
        ]);

        return response()->json([
            'message' => 'OAuth URL generated successfully',
            'data' => [
                'oauth_url' => $oauthUrl,
            ],
        ], 200);
    }

    public function updateAutomatedMessages(int $id, Request $request)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        $validated = $request->validate([
            'accept_message' => ['nullable', 'string', 'max:1000'],
            'closing_message' => ['nullable', 'string', 'max:1000'],
        ]);

        $connection->update($validated);

        broadcast(new ConnectionUpdated($connection));

        return response()->json([
            'message' => 'Automated messages updated successfully',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 200);
    }

    /**
     * Opt in to importing the WhatsApp chat list when the instance pairs.
     *
     * The flag itself has always lived in `credentials` and been written as a
     * side effect of `connect()`. That put the choice on the same screen as the
     * QR code — and the provider only exposes the chat list *at pairing time*,
     * so the moment the phone scanned, the checkbox stopped meaning anything
     * while still looking exactly as clickable as before. This endpoint lets the
     * wizard ask for it a step earlier, where the answer can still take effect.
     *
     * ⚠️ Deliberately refuses once an import has been queued or run. Storing a
     * flag nothing will ever read is worse than saying no: the customer would
     * come back tomorrow to a switch that is on and a history that never
     * arrived, with nothing anywhere to explain the gap.
     */
    public function updateHistoryImport(int $id, Request $request)
    {
        $connection = $request->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::WhatsappApiway) {
            return response()->json([
                'message' => 'Chat history import is only available on WhatsApp API Way connections.',
            ], 422);
        }

        $validated = $request->validate([
            'import_history' => ['required', 'boolean'],
        ]);

        $credentials = $connection->credentials ?? [];
        $state = $credentials['history_import']['status'] ?? null;

        if (in_array($state, ['queued', 'running', 'done', 'unsupported'], true)) {
            return response()->json([
                'message' => 'This instance has already paired — the chat list is only available at pairing time.',
            ], 422);
        }

        $credentials['import_history'] = (bool) $validated['import_history'];
        $connection->update(['credentials' => $credentials]);

        broadcast(new ConnectionUpdated($connection));

        return response()->json([
            'message' => 'Chat history import updated successfully',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 200);
    }

    /**
     * "Import phone contacts", step 1: read the phone's address book and work
     * out what an import would do. Nothing is saved; the dashboard polls
     * phoneContactsPreview() and shows the result before anyone confirms.
     */
    public function startPhoneContactsPreview(int $id, Request $request)
    {
        $connection = $this->phoneContactsConnection($id, $request);

        if (\App\Jobs\ImportPhoneContacts::isRunning($connection)) {
            return $this->contactsImportRunning();
        }

        if (\App\Services\Contact\PhoneContactsPreview::begin($connection->id)) {
            \App\Jobs\PreviewPhoneContacts::dispatch($connection->id);
        }

        return response()->json(['data' => $this->previewPayload($connection->id)], 202);
    }

    /** "Import phone contacts", the preview: what would be created and renamed. */
    public function phoneContactsPreview(int $id, Request $request)
    {
        $connection = $this->phoneContactsConnection($id, $request);

        return response()->json(['data' => $this->previewPayload($connection->id)]);
    }

    /**
     * "Import phone contacts", step 2: save the rows of the preview someone
     * confirmed. `skip` names the rows they unticked; everything else on the
     * preview is saved, after the rules are checked again.
     */
    public function importPhoneContacts(int $id, Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'skip' => ['sometimes', 'array', 'max:50000'],
            'skip.*' => ['string', 'max:64'],
        ]);

        $connection = $this->phoneContactsConnection($id, $request);
        $preview = \App\Services\Contact\PhoneContactsPreview::get($connection->id);

        if (($preview['status'] ?? null) !== 'ready' || ! hash_equals((string) ($preview['token'] ?? ''), $validated['token'])) {
            return response()->json([
                'message' => 'This preview has expired. Open the import again to see the current contacts.',
                'code' => 'contacts_preview_expired',
            ], 410);
        }

        $skip = array_flip($validated['skip'] ?? []);
        $confirmed = array_values(array_filter(
            $preview['rows'] ?? [],
            fn (array $row) => ! isset($skip[$row['key']]),
        ));

        if ($confirmed === []) {
            return response()->json([
                'message' => 'Select at least one contact to import.',
                'code' => 'nothing_selected',
            ], 422);
        }

        $rows = array_merge(
            array_map(fn (array $row) => [
                'action' => $row['action'], 'phone' => $row['phone'], 'lid' => $row['lid'], 'name' => $row['name'],
            ], $confirmed),
            array_map(fn (array $row) => ['action' => 'same'] + $row, $preview['same'] ?? []),
        );

        if (! \App\Jobs\ImportPhoneContacts::start($connection, $rows, count($confirmed))) {
            return $this->contactsImportRunning();
        }

        \App\Services\Contact\PhoneContactsPreview::forget($connection->id);

        return response()->json([
            'message' => 'Contact import started',
            'data' => $connection->fresh()->toResource(ConnectionResource::class),
        ], 200);
    }

    private function phoneContactsConnection(int $id, Request $request): Connection
    {
        $connection = $request->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::WhatsappApiway) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => 'Importing phone contacts is only available on WhatsApp API Way connections.',
                'code' => 'channel_not_supported',
            ], 422));
        }

        if ($connection->status !== ConnectionStatus::Active || empty($connection->credentials['instance_id'])) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => 'Connect this number before importing its contacts.',
                'code' => 'connection_inactive',
            ], 422));
        }

        return $connection;
    }

    private function contactsImportRunning()
    {
        return response()->json([
            'message' => 'A contact import is already running for this connection.',
            'code' => 'contacts_import_running',
        ], 409);
    }

    /** The preview as the dashboard reads it: no internal-only rows. */
    private function previewPayload(int $connectionId): array
    {
        $preview = \App\Services\Contact\PhoneContactsPreview::get($connectionId);

        if (! $preview) {
            return ['status' => 'none'];
        }

        if (($preview['status'] ?? null) !== 'ready') {
            return ['status' => $preview['status'] ?? 'none'];
        }

        return [
            'status' => 'ready',
            'token' => $preview['token'],
            'expires_at' => $preview['expires_at'],
            'counts' => $preview['counts'],
            'rows' => array_map(fn (array $row) => [
                'key' => $row['key'],
                'action' => $row['action'],
                'phone' => $row['phone'],
                'name' => $row['name'],
                'name_before' => $row['name_before'],
                'customer_before' => $row['customer_before'],
                'customer_after' => $row['customer_after'],
            ], $preview['rows']),
        ];
    }

    /**
     * Run the chat history import again. WhatsApp can keep sending history for
     * minutes after pairing, and a run that came too early has no other way
     * to see what arrived after it. Safe to repeat: chats already here are
     * skipped and no message id is stored twice.
     */
    public function rerunHistoryImport(int $id, Request $request)
    {
        $connection = $request->user()->tenant->connections()->findOrFail($id);

        if ($connection->channel !== Channel::WhatsappApiway) {
            return response()->json([
                'message' => 'Chat history import is only available on WhatsApp API Way connections.',
            ], 422);
        }

        if ($connection->status !== ConnectionStatus::Active) {
            return response()->json([
                'message' => 'Connect this number before importing its chat history.',
                'code' => 'connection_inactive',
            ], 422);
        }

        if (! \App\Jobs\ImportWhatsappChatHistory::rerun($connection)) {
            return response()->json([
                'message' => 'A chat history import is already running for this connection.',
                'code' => 'history_import_running',
            ], 409);
        }

        $connection->refresh();
        broadcast(new ConnectionUpdated($connection));

        return response()->json([
            'message' => 'Chat history import started',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 200);
    }

    /**
     * Link/unlink a "Respond with AI" agent to this connection. A null
     * agent_id turns the feature off; the agents themselves are managed in
     * AiSuggestController.
     */
    public function updateAiSuggest(int $id, Request $request)
    {
        $connection = request()->user()->tenant->connections()->findOrFail($id);

        $validated = $request->validate([
            'agent_id' => ['nullable', 'integer'],
        ]);

        $agentId = $validated['agent_id'] ?? null;

        if ($agentId !== null) {
            // Must be one of this tenant's AI Hub agents (the same agents the
            // flow AIAgent nodes use).
            AiHubAgent::where('id', $agentId)
                ->whereHas('aiHubTenant', fn ($q) => $q->where('tenant_id', request()->user()->tenant_id))
                ->firstOrFail();
        }

        $connection->update(['ai_suggest_agent_id' => $agentId]);
        $connection->load('aiSuggestAgent');

        broadcast(new ConnectionUpdated($connection));

        return response()->json([
            'message' => 'AI suggestions updated successfully',
            'data' => $connection->toResource(ConnectionResource::class),
        ], 200);
    }

    /**
     * Email is a shared inbox: no flow ever runs on it and there is no AI → human
     * handoff, so a schedule would have nothing to gate.
     */
    private function assertSupportsServiceHours(Connection $connection): void
    {
        if ($connection->channel === Channel::Email) {
            abort(422, 'Service hours do not apply to email connections.');
        }
    }

    /**
     * Return the connection's service hours (falling back to a sensible default
     * when nothing has been configured yet) plus the live open/closed state.
     *
     * Also carries what decides a handoff on this connection
     * (`human_availability`) and how many people could take one right now —
     * the form puts the choice next to the schedule it can replace, and the
     * count is what tells somebody choosing "an agent is online" whether that
     * is true at this moment.
     *
     * `schedule` names the library schedule these hours follow (Settings →
     * Service hours), with the other connections that follow it too — the form
     * says so before anyone edits hours that are shared.
     */
    public function serviceHours(int $id)
    {
        $tenant = request()->user()->tenant;
        $connection = $tenant->connections()->findOrFail($id);
        $this->assertSupportsServiceHours($connection);

        // The tenant's own clock, so the schedule this form offers is already
        // in the hours the business keeps rather than in UTC.
        $config = $connection->service_hours ?: BusinessHours::defaultConfig($tenant);

        $schedule = $connection->serviceHourSchedule;

        return response()->json([
            'data' => array_merge($config, [
                'is_open_now' => BusinessHours::isOpen($connection),
                'human_availability' => $connection->humanAvailability()->value,
                'online_agents_now' => HumanAvailabilityGate::onlineAgents($connection)->count(),
                'schedule_id' => $schedule?->id,
                'schedule' => $schedule ? [
                    'id' => $schedule->id,
                    'name' => $schedule->name,
                    'other_connections' => $schedule->connections()
                        ->whereKeyNot($connection->id)
                        ->orderBy('name')
                        ->get(['id', 'name', 'channel'])
                        ->map(fn (Connection $other) => [
                            'id' => $other->id,
                            'name' => $other->name,
                            'channel' => $other->channel?->value,
                        ])
                        ->values(),
                ] : null,
            ]),
        ], 200);
    }

    /**
     * Update the connection's service hours.
     *
     * The hours live in the workspace library (Settings → Service hours) and
     * the connection follows one schedule. `schedule_id` says which:
     *
     * - an id → follow that schedule; the week sent with it, if any, edits the
     *   schedule — and therefore every connection that follows it;
     * - `null` → hours of its own: a new schedule is created from the week
     *   sent (named `schedule_name`, or after the connection) as soon as the
     *   hours are switched on, so hours typed here land in Settings too;
     * - absent (older clients) → whatever the connection already follows.
     *
     * Switched off with no schedule, the week is kept as an unlinked copy:
     * nobody chose to keep those hours yet, and the library should not fill up
     * with the default week the form offers.
     */
    public function updateServiceHours(int $id, Request $request, ServiceHourSchedules $schedules)
    {
        $tenant = request()->user()->tenant;
        $connection = $tenant->connections()->findOrFail($id);
        $this->assertSupportsServiceHours($connection);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'schedule_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('service_hour_schedules', 'id')->where('tenant_id', $tenant->id),
            ],
            'schedule_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            // `sometimes`: a client that predates the choice must not reset it
            // by not knowing it exists.
            'human_availability' => ['sometimes', Rule::enum(HumanAvailability::class)],
        ] + ServiceHourSchedules::fieldRules('required_without:schedule_id'));

        $enabled = (bool) $validated['enabled'];
        $sentWeek = array_key_exists('days', $validated);
        $fields = [
            'timezone' => $validated['timezone'] ?? null,
            'days' => $validated['days'] ?? [],
            'away_message' => $validated['away_message'] ?? null,
        ];

        DB::transaction(function () use ($validated, $connection, $tenant, $schedules, $enabled, $sentWeek, $fields) {
            $target = array_key_exists('schedule_id', $validated)
                ? ($validated['schedule_id'] ? $tenant->serviceHourSchedules()->find($validated['schedule_id']) : null)
                : $connection->serviceHourSchedule;

            if ($target) {
                if ($sentWeek) {
                    $schedules->update($target, $fields);
                }
                $schedules->link($connection->refresh(), $target, $enabled);
            } elseif ($sentWeek && $enabled) {
                $schedule = $schedules->create(
                    $tenant,
                    $validated['schedule_name'] ?? $connection->name,
                    $fields,
                );
                $schedules->link($connection, $schedule, true);
            } else {
                $config = $sentWeek
                    ? [
                        'timezone' => $fields['timezone'],
                        'days' => ServiceHourSchedules::normalizeDays($fields['days']),
                        'away_message' => $fields['away_message'] ?? '',
                    ]
                    : ($connection->service_hours ?: BusinessHours::defaultConfig($tenant));

                $connection->forceFill([
                    'service_hour_schedule_id' => null,
                    'service_hours' => array_merge($config, ['enabled' => $enabled]),
                ])->save();
            }

            if (isset($validated['human_availability'])) {
                $connection->refresh()->update(['human_availability' => $validated['human_availability']]);
            }
        });

        broadcast(new ConnectionUpdated($connection->refresh()));

        return $this->serviceHours($id);
    }

    private function instagramOauth(Connection $connection): string
    {
        // Create state parameter with connection_id
        $state = base64_encode(json_encode([
            'connection_id' => $connection->id,
            'timestamp' => time(),
        ]));

        $clientId = InstagramConfig::clientId();
        $redirectUri = InstagramConfig::redirectUri(); // Tidak di-encode
        // Scopes are baked into the token at authorization time, so an account
        // connected before publishing existed holds a token without those two
        // permissions and cannot be upgraded in place — it has to come back
        // through here. That is why the post grid surfaces a "reconnect" prompt
        // on Meta's permission errors rather than just reporting them.
        $scope = urlencode(implode(',', [
            'instagram_business_basic',
            'instagram_business_manage_messages',
            'instagram_business_content_publish',
            'instagram_business_manage_comments',
        ])); // Di-encode

        Log::info('Generating Instagram OAuth URL', [
            'connection_id' => $connection->id,
            'redirect_uri_in_oauth' => $redirectUri,
        ]);

        // Build URL manual sesuai contoh Meta
        $oauthUrl = 'https://www.instagram.com/oauth/authorize'
            .'?force_reauth=true'
            ."&client_id={$clientId}"
            ."&redirect_uri={$redirectUri}"
            .'&response_type=code'
            ."&scope={$scope}"
            ."&state={$state}";

        return $oauthUrl;
    }

    private function tiktokOauth(Connection $connection): string
    {
        // Create state parameter with connection_id (same shape as Instagram's)
        $state = base64_encode(json_encode([
            'connection_id' => $connection->id,
            'timestamp' => time(),
        ]));

        return TikTokAuthClient::authorizeUrl($state);
    }

    private function messengerOauth(Connection $connection): string
    {
        // channel marks the state so the shared /oauth/facebook/callback route
        // can tell this popup flow apart from WhatsApp Embedded Signup.
        $state = base64_encode(json_encode([
            'connection_id' => $connection->id,
            'channel' => Channel::Messenger->value,
            'timestamp' => time(),
        ]));

        $appId = FacebookConfig::appId();
        $redirectUri = urlencode(FacebookConfig::redirectUri());

        // auth_type=rerequest: once a user has completed this app's login,
        // Facebook silently skips the "choose the Pages" screen on later
        // logins — anyone who opted in zero Pages would be stuck with an
        // empty /me/accounts forever. rerequest re-shows that screen so the
        // user can add the missing Page(s).
        $url = 'https://www.facebook.com/v25.0/dialog/oauth'
            ."?client_id={$appId}"
            ."&redirect_uri={$redirectUri}"
            .'&response_type=code'
            .'&auth_type=rerequest'
            .'&state='.urlencode($state);

        // Business-type apps use Facebook Login for Business: the dialog takes
        // a login configuration (config_id) and IGNORES the classic scope
        // param — without it the token carries no page permissions at all.
        // The configuration must grant pages_show_list + pages_messaging +
        // pages_manage_metadata over the Pages asset (user access token).
        if ($messengerConfigId = FacebookConfig::messengerConfigId()) {
            return $url.'&config_id='.urlencode($messengerConfigId);
        }

        // Consumer-type apps: classic scope-based request.
        // pages_show_list → /me/accounts, pages_messaging → Send API,
        // pages_manage_metadata → /{page}/subscribed_apps.
        return $url.'&scope='.urlencode('pages_show_list,pages_messaging,pages_manage_metadata');
    }
}
