<?php

namespace App\Services\Media;

use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\MimeTypes;

/**
 * Where media bytes live — in three roles, so that moving them to object
 * storage is a configuration change instead of an edit to every channel.
 *
 * - disk(): private media reached through signed links. Message attachments,
 *   avatars, contact photos, widget uploads, e-mail bodies and attachments.
 *   `media.disk` / MEDIA_DISK, default "local".
 *
 * - outbound(): short-lived copies a channel fetches the moment we send
 *   (Instagram, Messenger and API Way sending by URL). Deleted straight after,
 *   so an address valid for a couple of hours is plenty.
 *   `media.outbound_disk` / MEDIA_OUTBOUND_DISK, default "public".
 *
 * - published(): files whose address is written into something that keeps
 *   sending them for months — a flow node's attachment, a carousel card, a
 *   campaign's media (POST /api/uploads), a scheduled Instagram post. That
 *   address must never expire.
 *   `media.published_disk` / MEDIA_PUBLISHED_DISK, default "public".
 *
 * Three roles rather than one setting because they need three different
 * addresses once bytes leave the local disk: a signed link, a presigned URL
 * that lives for hours, and a permanent public URL. A single disk would give
 * two of them the wrong one.
 *
 * Nothing outside this class names a media disk. A test guards that.
 */
final class MediaStorage
{
    /** Private media. */
    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(self::diskName());
    }

    public static function diskName(): string
    {
        return (string) config('media.disk', 'local');
    }

    /**
     * The link handed out for a private file: our own signed route, whatever
     * disk holds the bytes.
     *
     * Same address and relative signature Laravel's `storage.local` route used,
     * so links already cached in dashboards stay valid. Its lifetime is ours to
     * choose (up to months); the route turns it into a short presigned URL when
     * the file is on object storage, where presigned URLs cannot outlive 7 days.
     */
    public static function signedUrl(string $path, DateTimeInterface $expiresAt): string
    {
        return url(URL::temporarySignedRoute('media.file', $expiresAt, ['path' => $path], absolute: false));
    }

    /**
     * A presigned URL for a private file on object storage, handed to a
     * browser by the signed route.
     *
     * The expiry is rounded to the hour so the address stays the same for an
     * hour: a browser that sees the same URL again uses its cached image
     * instead of downloading it from the bucket once more.
     *
     * Two things are added for the browser's sake:
     *
     * - The address is moved under our own host (`media.bucket_proxy`, Caddy
     *   forwards it to the bucket untouched). A customer whose DNS will not
     *   resolve the bucket's host (filters, ISP resolvers) otherwise gets
     *   ERR_NAME_NOT_RESOLVED on every attachment while the dashboard works.
     *
     * - Because the bytes are now served from the dashboard's origin, and many
     *   of them were sent by strangers (inbound attachments, widget uploads),
     *   the bucket is told how to answer: a type safe to render keeps rendering
     *   with the content type its extension says (never the one stored with
     *   the object), anything else is a download. An HTML or SVG file opened
     *   from here must never run as a page of our site.
     */
    public static function presignedUrl(string $path): string
    {
        $url = self::disk()->temporaryUrl($path, now()->startOfHour()->addHours(2), self::responseOverrides($path));

        return self::throughBucketProxy($url);
    }

    /**
     * Extensions a browser may show in place. Images and media that cannot
     * carry script, and PDF (its viewer runs outside the page's origin).
     * SVG is deliberately absent: opened on its own it is a document.
     */
    private const INLINE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'heic', 'heif', 'ico',
        'mp4', 'm4v', 'mov', 'webm', '3gp',
        'mp3', 'mpga', 'ogg', 'oga', 'opus', 'm4a', 'wav', 'aac', 'amr', 'flac', 'weba',
        'pdf', 'txt',
    ];

    /** @return array<string, string> */
    private static function responseOverrides(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $type = in_array($extension, self::INLINE_EXTENSIONS, true)
            ? (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? null)
            : null;

        if ($type === null) {
            return ['ResponseContentDisposition' => 'attachment'];
        }

        return [
            'ResponseContentType' => $extension === 'txt' ? 'text/plain; charset=utf-8' : $type,
            'ResponseContentDisposition' => 'inline',
        ];
    }

    /**
     * Rewrites https://{endpoint}/{bucket}/{root}/… to {proxy}/{bucket}/{root}/….
     * Only the origin changes: path and query (the signature covers both) stay
     * byte for byte. Anything that does not have the expected shape is left
     * alone rather than guessed at.
     */
    private static function throughBucketProxy(string $url): string
    {
        $proxy = trim((string) config('media.bucket_proxy'), '/');
        $disk = (array) config('filesystems.disks.'.self::diskName());
        $endpoint = rtrim((string) ($disk['endpoint'] ?? ''), '/');
        $bucket = (string) ($disk['bucket'] ?? '');

        if ($proxy === '' || $endpoint === '' || $bucket === '') {
            return $url;
        }

        $root = trim((string) ($disk['root'] ?? ''), '/');
        $prefix = $endpoint.'/'.$bucket.'/'.($root === '' ? '' : $root.'/');

        if (! str_starts_with($url, $prefix)) {
            return $url;
        }

        return url($proxy).substr($url, strlen($endpoint));
    }

    /**
     * The disk media used to live on, while it is being moved. A file the
     * signed route cannot find on the current disk is still served from here.
     */
    public static function legacyDisk(): ?FilesystemAdapter
    {
        $name = (string) config('media.legacy_disk');

        return $name === '' || $name === self::diskName() ? null : Storage::disk($name);
    }

    /**
     * Videos waiting to be compressed and sent (SendCompressedVideo).
     *
     * ⚠️ Always a local disk, never the media bucket, whatever MEDIA_DISK says:
     * ffmpeg needs a path, the file lives minutes, and round-tripping 200 MB
     * through object storage to read it back on the same server buys nothing.
     */
    public static function staging(): FilesystemAdapter
    {
        return Storage::disk((string) config('media.video.staging_disk', 'outbound-staging'));
    }

    /** Copies a channel fetches while we send. */
    public static function outbound(): FilesystemAdapter
    {
        return Storage::disk(self::outboundDiskName());
    }

    public static function outboundDiskName(): string
    {
        return (string) config('media.outbound_disk', 'public');
    }

    /**
     * An address a channel can fetch right now.
     *
     * On a local disk it is the /storage link on the platform domain — so a
     * local outbound disk must be the one served there (`public`). Anywhere
     * else it is a presigned URL that outlives the send by a wide margin.
     */
    public static function outboundUrl(string $path): string
    {
        if (self::isLocalDisk(self::outboundDiskName())) {
            return url('storage/'.self::encodePath($path));
        }

        // Presigned: the SDK encodes the key, so the raw path goes in.
        return self::outbound()->temporaryUrl($path, now()->addHours(2));
    }

    /** Files whose address is stored and reused for months. */
    public static function published(): FilesystemAdapter
    {
        return Storage::disk(self::publishedDiskName());
    }

    public static function publishedDiskName(): string
    {
        return (string) config('media.published_disk', 'public');
    }

    /**
     * An address that keeps working for as long as the file exists.
     *
     * Never a presigned URL: a flow would go on sending a link that died weeks
     * ago. Off the local disk it is the disk's own public URL, which for object
     * storage means its `url` setting (a public bucket path or a CDN).
     */
    public static function publishedUrl(string $path): string
    {
        if (self::isLocalDisk(self::publishedDiskName())) {
            return url('storage/'.self::encodePath($path));
        }

        // A public bucket URL is plain concatenation on Laravel's side, so the
        // encoding is ours to do.
        return self::published()->url(self::encodePath($path));
    }

    /**
     * A stored path as it may appear inside a URL.
     *
     * Stored names keep the customer's spelling — spaces, accents, parentheses
     * — and none of that is a URI character. A raw space ends the URL for some
     * fetchers; a raw UTF-8 byte is simply not allowed. This is the boundary
     * that rule belongs at, which is why the name itself does not pay for it.
     *
     * ⚠️ Per segment: the slashes are path structure and must survive, so
     * `rawurlencode` on the whole string (which would turn them into `%2F`)
     * is wrong. And `rawurlencode`, not `urlencode` — the latter writes a space
     * as `+`, which is form syntax and means a literal plus inside a path.
     *
     * ⚠️ Never pre-encode for `temporaryUrl()`: a presigned URL is built and
     * signed by the AWS SDK, which encodes the key itself, and encoding twice
     * produces a signature over a key the bucket does not have.
     */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }

    public static function isLocalDisk(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") === 'local';
    }
}
