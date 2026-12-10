<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Onboarding\OnboardingController;
use App\Http\Controllers\Controller;
use App\Events\UserPresenceUpdated;
use App\Http\Resources\MarketResource;
use App\Http\Resources\UserResource;
use App\Models\Connection;
use App\Services\Billing\BillingService;
use App\Services\Billing\SubscriptionGate;
use App\Services\Gallery\GalleryStorage;
use App\Services\Notification\WhatsappAlerts;
use App\Services\Onboarding\OnboardingState;
use App\Services\Social\SocialFeatures;
use App\Services\User\AvatarStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $user->load(['roles', 'permissions']);
        $tenant = $user->tenant;
        $data = $user->toResource(UserResource::class)->resolve($request);

        if ($tenant !== null) {
            // The country this workspace sells in. Fixed for good, so money can
            // be formatted and defaults chosen without asking again.
            $data['market'] = MarketResource::make($tenant->market)->resolve($request);

            $gate = app(SubscriptionGate::class);
            $data['entitlements'] = $gate->entitlements($tenant);

            // Mirrors EnsureSubscriptionActive so the UI can hide what the API would
            // 403 on. Entitlements alone are status-blind (they come from the plan
            // snapshot), so they cannot answer "is this tenant paid up?".
            $renewal = app(BillingService::class)->renewalDue($tenant);

            $data['billing'] = [
                'enforced' => (bool) config('services.billing.enforce'),
                'subscription_usable' => $gate->usable($tenant),
                // A renewal waiting to be paid by hand (Pix / hosted checkout):
                // the Billing badge and the plan page's renewal banner.
                'renewal_due' => $renewal ? [
                    'invoice_id' => $renewal->id,
                    // pix | checkout | card — a card here is one paid by hand
                    // with a saved card, so the banner opens the card form.
                    'method' => $renewal->payment_method?->value,
                    'amount_cents' => $renewal->amount_cents,
                    'currency' => $renewal->currency,
                    // The cycle it pays starts when the current one ends —
                    // that is the date the plan stops without it.
                    'due_date' => $renewal->period_start?->toIso8601String(),
                    'overdue' => $renewal->period_start !== null && $renewal->period_start->isPast(),
                ] : null,
                // A card plan whose renewal the bank refused (or that waits on
                // the cardholder): the same Billing badge, for a cycle that
                // has no invoice to pay by hand — it is paid with a new card.
                'card_payment_due' => $tenant->currentSubscription !== null
                    && app(BillingService::class)->renewalPaymentDue($tenant->currentSubscription) !== null,
                // The storage banner: 80, 95 or 100 (%) of what the workspace
                // has, or null. Every stored file counts, and a full storage
                // refuses uploads — see GalleryStorage::alertFor().
                'storage' => app(GalleryStorage::class)->alertFor($tenant),
            ];

            // Whether the first-run guide still stands between this workspace
            // and the dashboard. Computed from what it did (paid, rented,
            // skipped), never from a flag the client could forget to set.
            $data['onboarding'] = OnboardingController::payloadFor($tenant, app(OnboardingState::class));
        }

        // An affiliator: the Settings → Affiliate page appears for them. The
        // person, not the workspace — the commission is theirs.
        $affiliate = \App\Models\Affiliate::query()->where('user_id', $user->id)->first();
        $data['affiliate'] = $affiliate ? [
            'code' => $affiliate->code,
            'link' => $affiliate->link(),
            'is_active' => $affiliate->is_active,
        ] : null;

        // Platform switches the dashboard has to follow. Today one: whether the
        // AI Hub accepts tool definitions yet (config ai.tools.enabled). While
        // it does not, the builder hides the "AI agent with actions" node —
        // one saved in a flow still runs, as a plain AI agent.
        $data['platform'] = [
            'ai_tools' => (bool) config('ai.tools.enabled', false),
            // Whether the AI may book reservations yet (config
            // ai.tools.reservations) — the "Take reservations" capability of
            // that node. The calendar itself does not depend on it.
            'ai_reservation_tools' => \App\Services\Flow\AiToolNodes::reservationsEnabled(),
            // Whether the AI Hub can generate media yet (config ai.media.enabled).
            'ai_media' => (bool) config('ai.media.enabled', false),
            // Whether the API Way core places calls yet (config
            // services.apiway.calls). While it does not, the builder hides the
            // Call node; a saved one is stepped over.
            'apiway_calls' => (bool) config('services.apiway.calls', false),
            // Meta Ads metrics (config meta_ads.enabled). Off, the Integrations
            // card reads "coming soon" and nothing else about it shows.
            'meta_ads' => \App\Services\MetaAds\MetaAdsService::enabled(),
            // Feed Spark partner key saved in the Back Office. Without it the
            // Feed Spark page stays out of the menu.
            'feed_spark' => \App\Services\FeedSpark\FeedSparkConfig::configured(),
            // Prospecting (config prospecting.enabled). Off, the CRM tab stays
            // hidden even for plans that include the feature.
            'prospecting' => \App\Services\Prospecting\ProspectingConfig::enabled(),
            // TikTok, YouTube and Instagram comments, each off until its
            // platform approves the app (config/social.php).
            ...SocialFeatures::flags(),
        ];

        return response()->json([
            'data' => $data,
        ]);
    }

    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'current_password' => 'required_with:password|string',
            'password' => ['nullable', 'string', Password::defaults(), 'confirmed'],
        ]);

        // ⚠️ Changing the address the account is reachable at is a change of
        // ownership, so it costs the password too. It used to be free: anyone
        // holding a session — a stolen token, a laptop left open — could point
        // the account at their own address and keep it.
        $changingEmail = mb_strtolower(trim($validated['email'])) !== mb_strtolower((string) $user->email);

        if ($changingEmail || ! empty($validated['password'])) {
            if (! Hash::check($validated['current_password'] ?? '', $user->password)) {
                return response()->json([
                    'message' => 'Current password is incorrect',
                    'errors' => [
                        'current_password' => ['The current password is incorrect.'],
                    ],
                ], 422);
            }
        }

        // Update name and email
        $user->name = $validated['name'];
        $user->email = $validated['email'];

        // Update password only if provided
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        // ⚠️ Every other session this account had is now somebody else's,
        // whether that somebody is an attacker or a shared machine. A password
        // change that does not end them is a control that only looks like one —
        // the victim believes they have locked the door.
        //
        // The same applies to an e-mail change: if it was not the owner who
        // made it, the owner needs whatever sessions the other party holds to
        // stop working.
        if ($changingEmail || ! empty($validated['password'])) {
            $current = $request->user()?->currentAccessToken();

            $user->tokens()
                ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
                ->delete();
        }

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => $user->toResource(UserResource::class),
        ]);
    }

    /**
     * Your own photo.
     *
     * Ungated on purpose — no permission, no owner check. Every other write to
     * an account is somebody acting on somebody else and needs a rule for it;
     * this one is a person changing their own picture, and requiring a grant
     * for that would mean an agent whose role omitted it could never fix a
     * photo their manager uploaded of them.
     *
     * Returns just the link rather than the whole profile: the caller has the
     * rest of it already, and this is the only field that moved.
     */
    public function updateAvatar(Request $request, AvatarStorage $avatars)
    {
        $request->validate(['avatar' => AvatarStorage::rules()]);

        $user = $avatars->store($request->user(), $request->file('avatar'));

        return response()->json([
            'message' => 'Photo updated successfully',
            'avatar' => $user->avatar_url,
        ]);
    }

    public function destroyAvatar(Request $request, AvatarStorage $avatars)
    {
        $avatars->clear($request->user());

        return response()->json([
            'message' => 'Photo removed successfully',
            'avatar' => null,
        ]);
    }

    /**
     * The columns this person shows on one CRM list (Leads or Contacts), up to
     * five besides the name. Keys are the dashboard's own ("status",
     * "cf:size", "customer_cf:birthday"): the server stores them and never
     * reads them, so a key for a field deleted later is simply not drawn.
     * An empty list is a real choice (just the name); null goes back to the
     * list's default.
     */
    public function updateListColumns(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'list' => ['required', 'string', Rule::in(User::LIST_COLUMN_LISTS)],
            'columns' => ['present', 'nullable', 'array', 'max:'.User::MAX_LIST_COLUMNS],
            'columns.*' => ['string', 'max:100', 'regex:/^[a-z0-9_:]+$/', 'distinct'],
        ]);

        $stored = is_array($user->list_columns) ? $user->list_columns : [];

        if ($validated['columns'] === null) {
            unset($stored[$validated['list']]);
        } else {
            $stored[$validated['list']] = array_values($validated['columns']);
        }

        $user->list_columns = $stored ?: null;
        $user->save();

        return response()->json(['list_columns' => $user->listColumnSettings()]);
    }

    /**
     * Per-user display preferences: theme preset, light/dark, and language.
     *
     * Kept apart from update() so the frontend can persist a single click
     * without resending the whole profile — the settings page saves one control
     * at a time, and each of these is one control.
     *
     * Language rides along here because it is chosen on the same screen and by
     * the same click, but it is stored in its own column rather than in the
     * ui_preferences blob: that blob is cosmetic and the server never reads it,
     * whereas the language is the one preference a notification will have to
     * consult with nobody at the screen.
     */
    public function updatePreferences(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            // Unknown/retired theme ids are rejected here rather than stored and
            // silently ignored by the frontend fallback.
            'theme' => ['sometimes', 'string', Rule::in(['classic', 'studio'])],
            'appearance' => ['sometimes', 'string', Rule::in(['light', 'dark', 'system'])],
            // The primary colour (nuvemchat-fe-2 src/lib/accents.ts — keep the
            // two lists in step). Only presets: each is checked to carry white
            // text on its primary button, which a free colour could not promise.
            'accent' => ['sometimes', 'string', Rule::in(['blue', 'indigo', 'violet', 'pink', 'orange', 'green', 'teal'])],
            // The chat room theme: how a conversation is drawn (nuvemchat-fe-2
            // src/lib/roomThemes.ts — keep the two lists in step).
            'room' => ['sometimes', 'string', Rule::in(['plain', 'minimal', 'pingly', 'bubbles', 'outline', 'list', 'cards', 'solid', 'wallpaper', 'vivid'])],
            // The same list markets choose their default from, so a person can
            // never pick a language a market could not have been launched in.
            // Nullable is a real value: it means "follow my workspace's country
            // again", which is the only way back once something was chosen.
            'locale' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(config('markets.locales')))],
        ]);

        if (array_key_exists('locale', $validated)) {
            $user->locale = $validated['locale'];
            unset($validated['locale']);
        }

        $user->ui_preferences = array_merge($user->ui_preferences ?? [], $validated);
        $user->save();

        return response()->json([
            'ui_preferences' => $user->ui_preferences,
            'locale' => $user->locale,
        ]);
    }

    /**
     * Per-user notification settings: whether an incoming message is allowed to
     * raise a toast and play a sound, and which connections are exempted from
     * that individually.
     *
     * Partial like updatePreferences() — the settings page saves one switch at
     * a time, and future switches must not be wiped by a client that predates
     * them.
     */
    public function updateNotificationPreferences(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'incoming_messages' => ['sometimes', 'boolean'],
            'calls' => ['sometimes', 'boolean'],
            'muted_connection_ids' => ['sometimes', 'array'],
            'muted_connection_ids.*' => ['integer'],
            'whatsapp_alerts' => ['sometimes', 'array'],
            'whatsapp_alerts.connection_down' => ['sometimes', 'boolean'],
            'whatsapp_alerts.flow_failed' => ['sometimes', 'boolean'],
            'whatsapp_alerts.receipt_approved' => ['sometimes', 'boolean'],
            'whatsapp_alerts.receipt_rejected' => ['sometimes', 'boolean'],
            'whatsapp_alerts.incident_expiring' => ['sometimes', 'boolean'],
            'whatsapp_alerts.lead_summary' => ['sometimes', 'string', Rule::in(WhatsappAlerts::SUMMARY_MODES)],
            'whatsapp_alerts.ads_summary' => ['sometimes', 'string', Rule::in(WhatsappAlerts::ADS_SUMMARY_MODES)],
        ]);

        // Merged into what is stored, so flipping one alert never resets the others.
        if (array_key_exists('whatsapp_alerts', $validated)) {
            $stored = $user->notification_preferences['whatsapp_alerts'] ?? [];
            $validated['whatsapp_alerts'] = WhatsappAlerts::settings(array_merge(is_array($stored) ? $stored : [], $validated['whatsapp_alerts']));
        }

        if (array_key_exists('muted_connection_ids', $validated)) {
            // Narrowed to the tenant's own connections rather than rejected:
            // an id that no longer exists (connection deleted while the page was
            // open) cannot represent an intention worth keeping, and failing the
            // whole save over it would lose the switch the user actually flipped.
            $ownIds = Connection::where('tenant_id', $user->tenant_id)
                ->whereIn('id', $validated['muted_connection_ids'])
                ->pluck('id')
                ->all();

            $validated['muted_connection_ids'] = array_values(array_map('intval', $ownIds));
        }

        $user->notification_preferences = array_merge($user->notification_preferences ?? [], $validated);
        $user->save();

        return response()->json([
            'notification_preferences' => $user->notificationSettings(),
        ]);
    }

    /**
     * "This dashboard is still open and someone is behind it."
     *
     * The SPA calls this once a minute. Nothing else in the product can answer
     * the question: a Sanctum token proves someone signed in at some point, and
     * an Echo subscription is a fact about Reverb that no request handler can
     * read. Automatic routing needs the answer — see LastAgentRouter, which
     * would otherwise hand a returning customer to an empty chair.
     *
     * Deliberately writes nothing back. The caller has no use for a body, and
     * an empty response keeps the once-a-minute cost of the ping to a single
     * UPDATE.
     */
    public function heartbeat(Request $request)
    {
        // A Back Office operator looking at the workspace through impersonation
        // is not somebody at the desk. Presence now decides whether customers
        // are handed to a person at all (HumanAvailabilityGate), so counting the
        // operator would queue customers for nobody.
        if (! $this->isImpersonating($request)) {
            $request->user()->markSeen();
        }

        return response()->noContent();
    }

    /**
     * The agent's own Online/Offline switch.
     *
     * Offline takes the agent out of everything that routes work to a person
     * automatically: returning a customer to their last agent, the flow's
     * assign-to-agent action, and — on connections set to "an agent is
     * online" — whether a customer can reach a person at all. Signing in turns
     * it back on; reloading the page does not.
     */
    public function updatePresence(Request $request)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['online', 'offline'])],
        ]);

        if ($this->isImpersonating($request)) {
            return response()->json([
                'message' => __('Only the agent can change their own status.'),
                'code' => 'impersonation_read_only',
            ], 403);
        }

        $user = $request->user();

        if ($user->setPresence($validated['status'] === 'online')) {
            // Signalled after the write, so a tab that refetches on the event
            // reads the new value.
            broadcast(new UserPresenceUpdated($user->id, $user->presenceStatus()));
        }

        // Going Online is also proof somebody is at the desk right now, so the
        // switch takes effect from this second instead of from the next ping.
        if ($validated['status'] === 'online') {
            $user->markSeen();
        }

        return response()->json([
            'presence' => $user->presenceStatus(),
        ]);
    }

    private function isImpersonating(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->name === 'impersonation';
    }
}
