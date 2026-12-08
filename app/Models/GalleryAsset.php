<?php

namespace App\Models;

use App\Enums\Gallery\AssetOrigin;
use App\Enums\Gallery\AssetType;
use App\Services\Media\MediaRetention;
use App\Services\Media\MediaStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * One file in a tenant's media library.
 *
 * The row is the asset — there is no soft delete. A gallery that keeps deleted
 * bytes on disk is a gallery whose usage figure is a lie, and the figure is the
 * thing the customer is paying against.
 */
class GalleryAsset extends Model
{
    protected $fillable = [
        'tenant_id',
        'origin',
        'folder_id',
        'message_id',
        'uuid',
        'public_filename',
        'uploaded_by_user_id',
        'name',
        'path',
        'mime_type',
        'type',
        'size_bytes',
        'checksum',
        'last_used_at',
        'meta',
    ];

    /** Rows made without saying otherwise are library files. */
    protected $attributes = [
        'origin' => 'gallery',
    ];

    protected $casts = [
        'origin' => AssetOrigin::class,
        'folder_id' => 'integer',
        'type' => AssetType::class,
        'size_bytes' => 'integer',
        'last_used_at' => 'datetime',
        'meta' => 'array',
    ];

    /**
     * The path is an internal storage location and the checksum is how the
     * upload path recognises a duplicate; neither is anyone's business outside
     * this server, and a field serialized into JSON is published whether or not
     * a screen renders it.
     */
    protected $hidden = ['path', 'checksum'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /** Where the file is filed in the library. Null = the top level. */
    public function folder()
    {
        return $this->belongsTo(GalleryFolder::class, 'folder_id');
    }

    /** The message a `message` row was read off. */
    public function message()
    {
        return $this->belongsTo(Message::class);
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * Files put in the library on purpose (`origin = gallery`) — the ones the
     * gallery owns, serves from its own route and deduplicates uploads against.
     *
     * ⚠️ Not "the files the quota counts" any more: since Nov 2026 every row
     * counts (see AssetOrigin), and GalleryStorage sums the whole tenant.
     */
    public function scopeKept(Builder $query): Builder
    {
        return $query->where('origin', AssetOrigin::Gallery->value);
    }

    /**
     * Rows whose URL outlives any retention window.
     *
     * ⚠️ Every caller that writes a gallery URL somewhere it will be sent again
     * later — a flow node, a campaign, a product, the flow assistant, MCP —
     * must use this. A `message` row's URL dies with the message's media, an
     * `ai` row's after its retention, and a flow that saved either would start
     * failing a month later with nothing on the screen to say why.
     */
    public function scopePermanent(Builder $query): Builder
    {
        return $query->whereNotIn('origin', AssetOrigin::temporaryValues());
    }

    public function isLinked(): bool
    {
        return $this->origin->isLinked();
    }

    /**
     * The URL a channel fetches the bytes from, and the one the browser renders.
     *
     * Signed with no expiry, which is the whole difference between this and
     * message media. A message's URL is deliberately mortal — it dies with the
     * file the retention sweep will delete. A gallery asset has no such date:
     * it lives until the tenant deletes it, and every message ever sent with it
     * points here, so a link that expired on a schedule would turn old bubbles
     * into broken images for no reason anyone could see.
     *
     * The filename is part of the signed URL on purpose. `OutboundMedia` reads
     * the extension off the last path segment to work out the MIME type, and
     * WhatsApp shows that segment as the document's name — a URL ending in a
     * bare uuid arrives as an untyped, unnamed file.
     */
    public function publicUrl(): ?string
    {
        // Linked rows answer with the address their bytes already have, so a
        // file picked from the gallery goes out through exactly the URL the
        // flow or the message it came from uses. Null only for a `message` row
        // whose retention has closed and which the next purge will remove.
        if ($this->origin === AssetOrigin::Message) {
            return $this->message !== null
                ? MediaRetention::signedUrl($this->path, $this->message)
                : null;
        }

        if ($this->origin->isLinked()) {
            return MediaStorage::publishedUrl($this->path);
        }

        return URL::signedRoute('gallery.file', [
            'uuid' => $this->uuid,
            'filename' => $this->public_filename,
        ]);
    }

    /**
     * The disk this row's bytes live on: the library's own disk for a file
     * kept in the gallery, the message-media disk for a chat attachment, the
     * published disk for everything uploaded for a flow, a campaign or the AI.
     */
    public function storageDisk(): Filesystem
    {
        if ($this->origin === AssetOrigin::Gallery) {
            return Storage::disk((string) config('gallery.disk', 'local'));
        }

        return $this->origin === AssetOrigin::Message ? MediaStorage::disk() : MediaStorage::published();
    }

    /** The file itself, or null when its bytes are gone. */
    public function contents(): ?string
    {
        try {
            $contents = $this->storageDisk()->get($this->path);
        } catch (\Throwable) {
            return null;
        }

        return is_string($contents) ? $contents : null;
    }

    /**
     * The name to give the file where a person will read it (an e-mail
     * attachment): what it was called in the gallery, with the extension the
     * stored file has when the display name lost it.
     */
    public function downloadName(): string
    {
        $name = trim((string) $this->name);
        $extension = pathinfo((string) $this->public_filename, PATHINFO_EXTENSION);

        if ($name === '') {
            return (string) $this->public_filename;
        }

        return pathinfo($name, PATHINFO_EXTENSION) === '' && $extension !== '' ? $name.'.'.$extension : $name;
    }

    /** Bytes as a human figure, for notifications and logs. */
    public static function formatBytes(int $bytes, int $precision = 1): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        $value = $bytes / (1024 ** $power);

        return ($power === 0 ? (string) (int) $value : number_format($value, $precision, ',', '.'))
            . ' ' . $units[$power];
    }
}
