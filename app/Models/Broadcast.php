<?php

namespace App\Models;

use App\Enums\Broadcast\ContentType;
use App\Enums\Broadcast\RecipientStatus;
use App\Enums\Broadcast\Source;
use App\Enums\Broadcast\Status;
use App\Services\Access\ContactAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A broadcast campaign.
 *
 * ⚠️ Never `use Illuminate\Support\Facades\Broadcast` in a file that also uses
 * this model — the names collide. The `broadcast()` helper the send path calls
 * is a function, so it is unaffected.
 */
class Broadcast extends Model
{
    protected $fillable = [
        'tenant_id',
        'connection_id',
        'created_by',
        'tag_id',
        'name',
        'status',
        'source',
        'resolve_after',
        'content_type',
        'payload',
        'scheduled_at',
        'rate_per_minute',
        'total_recipients',
        'sent_count',
        'failed_count',
        'skipped_count',
        'started_at',
        'finished_at',
        'last_tick_at',
        'error',
        // ses | smtp, for e-mail campaigns — see SesRouting.
        'delivery_route',
    ];

    /**
     * Mirrors the column defaults, so a model fresh out of create() already
     * answers `source` before it has been re-read — start() branches on it in
     * the same request.
     */
    protected $attributes = [
        'source' => 'campaign',
        'resolve_after' => false,
    ];

    protected $casts = [
        'status' => Status::class,
        'source' => Source::class,
        'resolve_after' => 'boolean',
        'content_type' => ContentType::class,
        'payload' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'last_tick_at' => 'datetime',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connection()
    {
        // `connection` is a reserved Eloquent property name (the DB connection),
        // so the relation has to be read through getRelationValue() rather than
        // ->connection. See the same trap on Message/Conversation.
        return $this->belongsTo(Connection::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function recipients()
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    /**
     * The campaigns this user may see. A campaign is a list of people, so
     * somebody who does not see every contact sees the ones they created and
     * the ones sent from their connections whose contacts the whole team
     * sees — on a number where each attendant sees only their own customers,
     * a colleague's recipient list is a list of the colleague's customers.
     *
     * Seeing one, and pausing or cancelling it, is this scope. Sending from it
     * is sendableBy().
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('broadcasts.tenant_id', $user->tenant_id)
            ->when(! ContactAccess::seesAll($user), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('broadcasts.created_by', $user->id)
                ->orWhereIn('broadcasts.connection_id', ContactAccess::teamConnectionIds($user))));
    }

    /**
     * Whether this user may make it send. It goes out as that connection, so
     * it takes access to the connection, like writing from it in the inbox —
     * seeing every contact is not enough.
     */
    public function sendableBy(User $user): bool
    {
        return (int) $this->tenant_id === (int) $user->tenant_id
            && $user->canAccessConnection((int) $this->connection_id);
    }

    /**
     * The channel this campaign sends on. Goes through getRelationValue for the
     * reason above — `$broadcast->connection` would hand back the DB connection
     * name, not the model.
     */
    public function channel(): ?\App\Enums\Connection\Channel
    {
        return $this->getRelationValue('connection')?->channel;
    }

    public function pendingCount(): int
    {
        return $this->recipients()
            ->where('status', RecipientStatus::Pending)
            ->count();
    }

    /**
     * How many recipients one batch may claim.
     *
     * Sized to roughly ten seconds of work so the pump re-reads the campaign's
     * status (pause, cancel) that often, and capped so a paused campaign never
     * has a long tail of already-claimed sends still going out.
     */
    public function batchSize(): int
    {
        return (int) max(1, min(25, ceil($this->rate_per_minute / 6)));
    }

    /** Seconds to wait before the next batch, to hold the configured rate. */
    public function batchDelaySeconds(): int
    {
        return (int) max(1, round($this->batchSize() / max(1, $this->rate_per_minute) * 60));
    }
}
