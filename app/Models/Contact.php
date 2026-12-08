<?php

namespace App\Models;

use App\Enums\Connection\Channel;
use App\Enums\Reservation\ReservationStatus;
use App\Events\ContactCreated;
use App\Services\Access\ContactAccess;
use App\Services\Contact\ContactConnections;
use App\Services\Media\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    protected $fillable = [
        'tenant_id',
        'customer_id',
        'external_id',
        'lid',
        'channel',
        'name',
        'name_locked',
        'name_source',
        'is_group',
        'username',
        'language',
        'language_source',
        'profile_synced_at',
        'photo_profile',
        'photo_synced_at',
        'group_synced_at',
        'group_removed_at',
        'broadcast_opted_out_at',
        'meta'
    ];

    /**
     * The name came from the address book of the phone a connection runs on
     * (`contacts.name_source`). It outranks the channel profile — the
     * WhatsApp push name a customer gives themselves — and is outranked by a
     * name typed by a person (`name_locked`).
     */
    public const NAME_SOURCE_PHONEBOOK = 'phonebook';

    /**
     * @param  bool  $updateProfile  Whether a name/username on an EXISTING contact
     *                               may be overwritten. False for callers whose
     *                               input is not attributable to anyone — see
     *                               WidgetController: an anonymous visitor must
     *                               not be able to rename a customer's contact.
     * @param  string|null  $nameSource  Where $name comes from: null = the
     *                                   channel profile, or NAME_SOURCE_PHONEBOOK.
     */
    public static function createFromExternalData(Connection $connection, string $externalId, string $name, ?string $username = null, bool $updateProfile = true, ?string $nameSource = null): self
    {
        $contact = self::firstOrCreate([
            'external_id' => $externalId,
            'tenant_id' => $connection->tenant_id,
        ], [
            'name' => $name,
            'name_source' => $nameSource,
            'username' => $username,
            'channel' => $connection->channel,
        ]);

        ContactConnections::link($contact, $connection);

        if (!$contact->wasRecentlyCreated && $updateProfile) {
            $updates = [];

            // Update name hanya jika belum di-lock oleh admin, data baru valid (bukan placeholder), dan berbeda.
            // Khusus Instagram: tolak juga jika $name berupa numeric ID (placeholder id user/bisnis Instagram).
            $isInstagramIdPlaceholder = $connection->channel === Channel::Instagram && ctype_digit($name);

            if ($contact->mayTakeNameFrom($nameSource) && $name && $name !== $externalId && !$isInstagramIdPlaceholder && $contact->name !== $name) {
                $updates['name'] = $name;
                $updates['name_source'] = $nameSource;
            }

            // Update username jika ada dan berbeda
            if ($username && $contact->username !== $username) {
                $updates['username'] = $username;
            }

            if (!empty($updates)) {
                $contact->update($updates);
            }
        }

        return $contact;
    }

    /**
     * Manual > phone address book > channel profile. A name typed by a person
     * is never overwritten; a name from the address book is overwritten only
     * by the address book again — so a customer saved as "Maria Silva -
     * Cliente Centro" does not turn back into "Mari 🌸" on her next message.
     */
    public function mayTakeNameFrom(?string $source): bool
    {
        if ($this->name_locked) {
            return false;
        }

        return $this->name_source !== self::NAME_SOURCE_PHONEBOOK || $source === self::NAME_SOURCE_PHONEBOOK;
    }

    protected $casts = [
        'channel' => Channel::class,
        'name_locked' => 'boolean',
        'is_group' => 'boolean',
        'profile_synced_at' => 'datetime',
        'photo_synced_at' => 'datetime',
        'group_synced_at' => 'datetime',
        'group_removed_at' => 'datetime',
        'broadcast_opted_out_at' => 'datetime',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * The connections this contact belongs to — what decides who may see them.
     * Written by ContactConnections only.
     */
    public function connections()
    {
        return $this->belongsToMany(Connection::class, 'contact_connections');
    }

    /** The contacts this user may see, in their workspace (ContactAccess). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query
            ->where('contacts.tenant_id', $user->tenant_id)
            ->when(! ContactAccess::seesAll($user), fn (Builder $q) => ContactAccess::contacts($q, $user));
    }

    /**
     * The person this identity belongs to (CRM). Set by CustomerResolver when
     * the contact is created; null only for groups and for contacts the
     * hourly `crm:link-contacts` sweep has not reached yet.
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Tags that belong to the person, not to a thread.
     *
     * Drawn from the same `tags` table the conversation tags use, so a
     * workspace has one vocabulary rather than two lists it has to choose
     * between before it can choose a word. What differs is the lifetime: a
     * conversation tag ends when the conversation is resolved, and this one
     * follows the customer into every thread they ever open.
     */
    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'contact_tags');
    }

    /**
     * Reservations still in play — pending, offered, awaiting payment or
     * confirmed, and ahead of us. What the inbox marks the person's
     * conversations with (Reservation::markerOf), whichever thread they
     * write from.
     */
    public function openReservations()
    {
        return $this->hasMany(Reservation::class)
            ->whereIn('status', ReservationStatus::openValues())
            ->where('starts_at', '>', now())
            ->orderBy('starts_at');
    }

    /**
     * A group whose inbound messages are dropped at ingest. The contact itself
     * keeps being maintained — name and photo still follow the channel — so
     * restoring it later brings back a group that is still correctly labelled.
     */
    public function isRemovedGroup(): bool
    {
        return $this->is_group && $this->group_removed_at !== null;
    }

    /**
     * Asked not to receive campaigns. Agents may still reply by hand and
     * automations still run — this only gates broadcasts, which is the scope
     * the opt-out was given in.
     */
    public function hasOptedOutOfBroadcasts(): bool
    {
        return $this->broadcast_opted_out_at !== null;
    }

    /**
     * Signed URL for the stored avatar, or null when there is none.
     *
     * `photo_profile` holds a path on the private disk, never a URL — three
     * resources now render the same contact (the contact itself, a group
     * message's sender, a reaction's author), so the signing lives here rather
     * than being copy-pasted per resource. Deliberately not in $appends: it
     * signs on every read and only the resources should pay for it.
     */
    public function getPhotoProfileUrlAttribute(): ?string
    {
        return $this->photo_profile
            ? MediaStorage::signedUrl($this->photo_profile, now()->addMonths(6))
            : null;
    }
}
