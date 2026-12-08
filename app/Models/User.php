<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Media\MediaStorage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable, HasApiTokens, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'whatsapp_number',
        'whatsapp_verified_at',
        // Null means "read the dashboard in whatever my workspace's country
        // speaks"; a value here is this person saying otherwise.
        'locale',
        'ui_preferences',
        'notification_preferences',
        'list_columns',
        'email_signature',
        'email_signature_in_replies',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'ui_preferences' => 'array',
            'notification_preferences' => 'array',
            'list_columns' => 'array',
            'email_signature_in_replies' => 'boolean',
            'last_seen_at' => 'datetime',
            'offline_since' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * The language to write to this person in.
     *
     * Their own choice when they made one; otherwise whatever their workspace's
     * country speaks. The column being null is not missing data — it is the
     * statement "follow my country", which is what almost every account wants
     * and what lets a market's default reach everyone who never opened
     * Settings.
     *
     * ⚠️ Named localeCode() and not locale(): `locale` is also the column, and
     * Eloquent resolves a missing attribute by looking for a method of the same
     * name and demanding it return a relation — so a method named after a
     * column throws on a model whose attribute was never loaded. Same trap as
     * Tenant::displayTimezone().
     */
    public function localeCode(): string
    {
        return $this->locale
            ?: ($this->tenant?->market?->default_locale ?: config('markets.default_locale'));
    }

    /**
     * A link that actually fetches this user's photo, or null when they have
     * none and the dashboard should fall back to their initials.
     *
     * `avatar_path` is deliberately outside $fillable: it is written by
     * AvatarStorage, which also deletes the file it replaces, and a path that
     * could arrive in an update payload would let a caller point a user at any
     * file on the disk.
     *
     * The expiry is rounded down to the start of the month on purpose. Minting
     * `now()->addMonths(6)` per serialization — what contact photos do — hands
     * the browser a different URL every time the agents page loads, so the same
     * unchanged face is downloaded again on each visit. Rounded, the string is
     * stable for a month and still no less than six months from lapsing.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return MediaStorage::signedUrl(
            $this->avatar_path,
            now()->startOfMonth()->addMonths(7),
        );
    }

    /**
     * This user's notification switches, filled in with the defaults.
     *
     * Everything the column can say is an *exception*: the product notifies by
     * default, and a user opts out of the whole thing or of individual
     * connections. So a null column, a missing key and a fresh account all have
     * to read the same — hence one place that answers the question, rather than
     * every caller repeating `?? true`.
     *
     * Enforcement lives in the dashboard, not here: incoming-message events are
     * broadcast on a per-connection channel shared by every agent who can see
     * that connection, so the server has no per-recipient moment at which to
     * apply this. It is stored on the account so the choice follows the person
     * to their other browser, not so the backend can act on it.
     *
     * @return array{incoming_messages: bool, muted_connection_ids: array<int, int>}
     */
    public function notificationSettings(): array
    {
        $stored = $this->notification_preferences ?? [];
        $muted = is_array($stored['muted_connection_ids'] ?? null) ? $stored['muted_connection_ids'] : [];

        return [
            'incoming_messages' => (bool) ($stored['incoming_messages'] ?? true),
            'muted_connection_ids' => array_values(array_unique(array_map('intval', $muted))),
            // Being rung for WhatsApp calls. On unless switched off: calls ring
            // everyone who can answer, and this is how one person says "not me"
            // (no headset, front desk) without an owner editing their role.
            // Enforced server-side — CallService decides who is rung.
            'calls' => (bool) ($stored['calls'] ?? true),
            // Alerts sent to this person's own WhatsApp — all off until chosen.
            'whatsapp_alerts' => \App\Services\Notification\WhatsappAlerts::settings(
                is_array($stored['whatsapp_alerts'] ?? null) ? $stored['whatsapp_alerts'] : []
            ),
        ];
    }

    /**
     * Whether this agent counts as available for work being routed to them
     * automatically: their own switch says Online *and* their dashboard has
     * reported in recently.
     *
     * Both halves are needed. The switch is the agent saying "not now"; the
     * heartbeat is the machine saying the agent is still there — an agent who
     * closes the laptop without flipping the switch must not keep customers
     * queueing for an empty chair.
     *
     * Never-seen reads as offline, which is the safe direction: the readers
     * (LastAgentRouter, the assign-to-agent action, HumanAvailabilityGate) fall
     * back to the normal queue or to the AI, so a deployment whose frontend has
     * not shipped the heartbeat yet keeps behaving exactly as it did before.
     */
    public function isOnline(): bool
    {
        if ($this->deactivated_at !== null || $this->offline_since !== null || $this->last_seen_at === null) {
            return false;
        }

        return $this->last_seen_at->gte(self::onlineSince());
    }

    /**
     * isOnline() as a query, for the questions asked of everybody at once
     * ("is anybody online on this connection?").
     */
    public function scopeOnline($query)
    {
        return $query->whereNull($query->qualifyColumn('offline_since'))
            ->whereNull($query->qualifyColumn('deactivated_at'))
            ->where($query->qualifyColumn('last_seen_at'), '>=', self::onlineSince());
    }

    /**
     * Whether this person no longer works here (AgentDeactivation).
     *
     * A deactivated account keeps its row, its name on its history and its
     * roles, so it can be switched back on; everything else treats it as gone:
     * it cannot sign in, reaches no connection, is never online, never routed
     * to, never notified and does not count as a seat.
     */
    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    /** The people who still work here: the seat count, pickers and recipient lists. */
    public function scopeActive($query)
    {
        return $query->whereNull($query->qualifyColumn('deactivated_at'));
    }

    /** Who deactivated this account. */
    public function deactivatedBy()
    {
        return $this->belongsTo(User::class, 'deactivated_by_user_id');
    }

    /** The oldest heartbeat that still counts as being at the desk. */
    public static function onlineSince(): \Illuminate\Support\Carbon
    {
        return now()->subSeconds((int) config('presence.online_seconds', 150));
    }

    /** The agent's own switch: what the dashboard shows and offers to flip. */
    public function presenceStatus(): string
    {
        return $this->offline_since === null ? 'online' : 'offline';
    }

    /**
     * Flip the agent's switch. Returns whether anything changed, so a second
     * click on the status already shown does not announce itself.
     *
     * `$by` is somebody else turning it off from the agent control page
     * (AgentControlController). Only ever towards Offline: going Online is the
     * agent's own act, and it forgets who switched them off — the answer to
     * "why is this person offline" is then simply that they are not.
     *
     * Written without touching `updated_at` for the same reason as markSeen().
     */
    public function setPresence(bool $online, ?User $by = null): bool
    {
        if ($online === ($this->offline_since === null)) {
            return false;
        }

        $setBy = ! $online && $by !== null && $by->getKey() !== $this->getKey()
            ? $by->getKey()
            : null;

        static::withoutTimestamps(function () use ($online, $setBy) {
            $this->forceFill([
                'offline_since' => $online ? null : now(),
                'offline_set_by_user_id' => $setBy,
            ])->saveQuietly();
        });

        return true;
    }

    /** Who turned this agent's switch to Offline, when it was not the agent. */
    public function offlineSetBy()
    {
        return $this->belongsTo(User::class, 'offline_set_by_user_id');
    }

    /**
     * Record a heartbeat. Written without touching `updated_at`: presence is
     * not a change to the user, and moving `updated_at` once a minute per
     * signed-in agent would make that column useless for anything else.
     *
     * Deliberately leaves the switch alone: a heartbeat says the dashboard is
     * open, not that the agent wants work. Reloading the page keeps Offline;
     * only signing in again turns it back on (AuthController::grant).
     */
    public function markSeen(): void
    {
        static::withoutTimestamps(function () {
            $this->forceFill(['last_seen_at' => now()])->saveQuietly();
        });
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the connections that the user has access to (for agents).
     */
    public function connections()
    {
        return $this->belongsToMany(Connection::class)->withTimestamps();
    }

    /**
     * Memoised result of accessibleConnectionIds(). Deliberately NOT named
     * $connections (that would collide with the relation) and NOT named
     * $connection (Eloquent reserves that for the DB connection name).
     *
     * @var array<int, int>|null
     */
    protected ?array $accessibleConnectionIdsCache = null;

    /**
     * Owners see every connection of their tenant, including ones created after
     * they were made owner — which is why they are never given connection_user
     * rows and must be answered by a role check rather than by the pivot.
     */
    public function canAccessAllConnections(): bool
    {
        return ! $this->isDeactivated() && $this->hasRole('owner');
    }

    /**
     * The connection ids this user may read. Meaningless for owners — callers
     * must check canAccessAllConnections() first, since an owner's pivot is
     * legitimately empty.
     *
     * @return array<int, int>
     */
    public function accessibleConnectionIds(): array
    {
        // ⚠️ A deactivated person reaches nothing, and this is the one place
        // that says so for every reader at once: the inbox (visibleTo), the
        // transfer target check, the flow's assign-agent action, return-to-
        // last-agent and the WhatsApp alerts all ask through here or through
        // canAccessConnection(). The pivot rows are kept so reactivating gives
        // back exactly the inboxes they had.
        if ($this->isDeactivated()) {
            return [];
        }

        return $this->accessibleConnectionIdsCache ??= $this->connections()
            ->where('connections.tenant_id', $this->tenant_id)
            ->pluck('connections.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Whether this user may read/act on the given connection.
     *
     * Accepts an id so callers that only have a foreign key don't have to load
     * the model just to ask.
     */
    public function canAccessConnection(Connection|int|string|null $connection): bool
    {
        if ($connection === null || $this->isDeactivated()) {
            return false;
        }

        $id = $connection instanceof Connection ? $connection->id : $connection;

        if ($connection instanceof Connection && (int) $connection->tenant_id !== (int) $this->tenant_id) {
            return false;
        }

        if ($this->canAccessAllConnections()) {
            // Still tenant-scoped: an owner of tenant A is not an owner of B.
            // For a bare id the caller is responsible for the tenant check —
            // every call site here resolves the connection tenant-scoped first.
            return true;
        }

        return in_array((int) $id, $this->accessibleConnectionIds(), true);
    }

    /**
     * Get the user's quick messages.
     */
    public function quickMessages()
    {
        return $this->hasMany(QuickMessage::class);
    }

    /**
     * The lists whose columns a person may choose, and how many besides the
     * name column. Five keeps a row readable at the width of a laptop.
     */
    public const LIST_COLUMN_LISTS = ['leads', 'contacts'];

    public const MAX_LIST_COLUMNS = 5;

    /**
     * The columns this person chose, per list; null = never chose, so the
     * dashboard shows that list's default (the column catalogue lives there,
     * next to the custom fields it is built from).
     *
     * @return array<string, list<string>|null>
     */
    public function listColumnSettings(): array
    {
        $stored = is_array($this->list_columns) ? $this->list_columns : [];

        return collect(self::LIST_COLUMN_LISTS)
            ->mapWithKeys(fn (string $list) => [$list => isset($stored[$list]) && is_array($stored[$list]) ? array_values($stored[$list]) : null])
            ->all();
    }
}
