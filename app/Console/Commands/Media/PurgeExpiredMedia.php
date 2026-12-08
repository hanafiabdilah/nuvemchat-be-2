<?php

namespace App\Console\Commands\Media;

use App\Enums\Conversation\Type;
use App\Enums\Message\AttachmentStatus;
use App\Models\AiMediaGeneration;
use App\Models\GalleryAsset;
use App\Models\Message;
use App\Services\Gallery\GalleryLibrary;
use App\Services\Media\MediaRetention;
use App\Services\Media\MediaStorage;
use App\Services\Message\StagedVideoUploads;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes message media once it is past its retention window.
 *
 * Storage is the one cost here that only ever grows: every photo, video and
 * audio note any customer ever sent stays on the disk forever, and a group
 * thread multiplies that by its member count for files nobody in the company
 * ever opens. Group media is therefore kept for 30 days and private media for
 * 90 (config/media.php).
 *
 * Only the file goes. The message row, its caption, its reactions and its
 * place in the thread stay put — the bubble turns into an "expired media"
 * marker, which is why this is a purge and not a delete.
 *
 * Two things are deliberate:
 *
 *   - Timestamps are NOT bumped. Writing `attachment = null` through the model
 *     would move `updated_at`, and `updated_at` is the cursor every client's
 *     message delta sync reads: the first pass over a year of backlog would
 *     hand every open dashboard tens of thousands of rows to re-download for
 *     no visible change. Clients converge without being told, because the
 *     signed URL they cached expires on exactly this date (MediaRetention).
 *
 *   - Candidates are walked oldest-first with a per-pass limit, so a large
 *     backlog drains over several runs instead of holding a lock and a worker
 *     for an hour on the first night.
 */
class PurgeExpiredMedia extends Command
{
    protected $signature = 'media:purge
                            {--limit=1000 : Messages to purge per conversation type in one pass}
                            {--dry-run : Report what would be freed without deleting anything}';

    protected $description = 'Delete message media past its retention window (group 30d / private 90d by default)';

    public function handle(): int
    {
        Heartbeat::ping('media:purge');

        // Videos uploaded for the composer that were never sent, or whose
        // compression job died before cleaning up. Not retention: they are
        // never media of any message, so this runs whatever retention says.
        if (! $this->option('dry-run') && ($staged = StagedVideoUploads::sweep()) > 0) {
            $this->line("Removed {$staged} staged video(s) nobody sent.");
        }

        if (! MediaRetention::enabled()) {
            $this->warn('Media retention is disabled (MEDIA_RETENTION_ENABLED=false) — nothing to do.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $messages = 0;
        $files = 0;
        $bytes = 0;

        foreach ([Type::Group, Type::Private] as $type) {
            $days = MediaRetention::daysFor($type);

            if ($days === null) {
                $this->line("{$type->value}: retention disabled, skipped.");

                continue;
            }

            $result = $this->purgeType($type, $days, $limit, $dryRun);

            $messages += $result['messages'];
            $files += $result['files'];
            $bytes += $result['bytes'];
        }

        $orphans = $this->purgeOrphanWidgetUploads($limit, $dryRun);
        $files += $orphans['files'];
        $bytes += $orphans['bytes'];

        $ai = $this->purgeAiMedia($limit, $dryRun);
        $files += $ai['files'];
        $bytes += $ai['bytes'];

        $summary = sprintf(
            '%s %d file(s) from %d message(s) plus %d orphan upload(s) and %d AI file(s), %s.',
            $dryRun ? 'Would free' : 'Freed',
            $files - $orphans['files'] - $ai['files'],
            $messages,
            $orphans['files'],
            $ai['files'],
            $this->humanBytes($bytes),
        );

        $this->info($summary);

        if (! $dryRun && $files > 0) {
            Log::info('media:purge '.$summary);
        }

        return self::SUCCESS;
    }

    /**
     * @return array{messages: int, files: int, bytes: int}
     */
    private function purgeType(Type $type, int $days, int $limit, bool $dryRun): array
    {
        $cutoff = now()->subDays($days);

        $messages = Message::query()
            ->whereNotNull('attachment')
            // Media we never downloaded (sent to us as a URL) costs us nothing
            // and is not ours to delete.
            ->where('attachment', 'not like', 'http%')
            ->where('created_at', '<', $cutoff)
            ->whereHas('conversation', fn ($q) => $q->where('type', $type))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'attachment', 'attachment_size', 'attachment_status', 'meta']);

        $purgedIds = [];
        $files = 0;
        $bytes = 0;

        foreach ($messages as $message) {
            foreach (MediaRetention::localPathsFor($message) as $path) {
                $knownSize = $path === $message->attachment ? $message->attachment_size : null;
                $size = $this->deleteFile($path, $dryRun, $knownSize);

                if ($size === null) {
                    continue;
                }

                $files++;
                $bytes += $size;
            }

            if ($dryRun) {
                continue;
            }

            if ($this->stripEmailAttachmentPaths($message)) {
                continue;
            }

            $purgedIds[] = $message->id;
        }

        if ($purgedIds !== []) {
            // Bulk, and without touching updated_at — see the class docblock.
            Message::withoutTimestamps(fn () => Message::whereIn('id', $purgedIds)->update([
                'attachment' => null,
                'attachment_status' => AttachmentStatus::Expired,
            ]));

            // The gallery's rows for these files go with them. The bulk update
            // above bypasses the model events MessageGalleryObserver listens on.
            app(GalleryLibrary::class)->forgetMessages($purgedIds);
        }

        $this->line(sprintf(
            '  %s: %d message(s) older than %d day(s), %d file(s), %s',
            $type->value,
            $messages->count(),
            $days,
            $files,
            $this->humanBytes($bytes),
        ));

        if ($messages->count() === $limit) {
            $this->line("  {$type->value}: hit the {$limit}-per-pass limit — more media is still waiting, the next run continues.");
        }

        return ['messages' => $messages->count(), 'files' => $files, 'bytes' => $bytes];
    }

    /**
     * E-mails keep one entry per attachment in meta and mirror only the first
     * into `attachment`, so those rows need their JSON rewritten rather than a
     * bulk update. The entries stay — the reading pane still lists what came
     * with the e-mail — they just lose the path and gain a marker.
     *
     * The HTML body (meta.email.html_path) is deliberately left alone: it is
     * the message itself, measured in kilobytes, not the media this command
     * exists to reclaim.
     */
    private function stripEmailAttachmentPaths(Message $message): bool
    {
        $meta = $message->meta;

        if (! is_array($meta['email']['attachments'] ?? null)) {
            return false;
        }

        $meta['email']['attachments'] = array_map(function ($attachment) {
            // A Gallery file sent from a template is the gallery's, not this
            // message's: it was never copied here and does not expire with it.
            if (is_array($attachment) && empty($attachment['path']) && isset($attachment['gallery_asset_id'])) {
                return $attachment;
            }

            unset($attachment['path']);
            $attachment['expired'] = true;

            return $attachment;
        }, $meta['email']['attachments']);

        Message::withoutTimestamps(fn () => $message->forceFill([
            'attachment' => null,
            'attachment_status' => AttachmentStatus::Expired,
            'meta' => $meta,
        ])->save());

        return true;
    }

    /**
     * Files the AI media node made, past `media.retention.ai_days`.
     *
     * They count against the workspace's storage, and are usually consumed
     * within minutes — cut into stickers, laid out in a PDF, sent once — so
     * keeping them forever would be paying for the scaffolding of a delivery
     * long after it was delivered.
     *
     * Its gallery row goes with it (so the meter comes down), and
     * GalleryLibrary::forgetGenerated() clears the generation's path and marks
     * every message that sent it expired — unlike the chat purge above, with
     * `updated_at` moved, because those bubbles hold an absolute URL with no
     * expiry a client could read. A few hundred a day per busy workspace.
     *
     * @return array{files: int, bytes: int}
     */
    private function purgeAiMedia(int $limit, bool $dryRun): array
    {
        $days = MediaRetention::aiDays();

        if ($days === null) {
            $this->line('  ai media: retention disabled, skipped.');

            return ['files' => 0, 'bytes' => 0];
        }

        $generations = AiMediaGeneration::query()
            ->whereNotNull('path')
            ->where('created_at', '<', now()->subDays($days))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'tenant_id', 'conversation_id', 'path', 'size_bytes']);

        $disk = MediaStorage::published();
        $files = 0;
        $bytes = 0;

        foreach ($generations as $generation) {
            $files++;
            $bytes += (int) $generation->size_bytes;

            if ($dryRun) {
                continue;
            }

            $path = $generation->path;

            try {
                $disk->delete($path);
            } catch (\Throwable $e) {
                // The rows still go: a file that will not delete today is a
                // cleanup problem, and leaving the rows would keep charging the
                // workspace for it.
                Log::warning('media:purge could not delete an AI media file', ['path' => $path, 'error' => $e->getMessage()]);
            }

            GalleryAsset::where('tenant_id', $generation->tenant_id)->where('path', $path)->delete();
            app(GalleryLibrary::class)->forgetGenerated($path);
        }

        $this->line(sprintf('  ai media: %d file(s) older than %d day(s), %s', $files, $days, $this->humanBytes($bytes)));

        if ($generations->count() === $limit) {
            $this->line("  ai media: hit the {$limit}-per-pass limit — more is still waiting, the next run continues.");
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Widget visitors upload a file first and send it in a second call. An
     * upload that never became a message is referenced by nothing, so it would
     * otherwise sit on disk forever.
     *
     * @return array{files: int, bytes: int}
     */
    private function purgeOrphanWidgetUploads(int $limit, bool $dryRun): array
    {
        $disk = MediaStorage::disk();

        $ttlHours = max(1, (int) config('media.widget_upload_ttl_hours', 24));
        $cutoff = now()->subHours($ttlHours)->getTimestamp();

        // One listing that already carries each file's age and size, instead of
        // a lastModified() per file: on object storage every one of those is a
        // round trip to the bucket. A folder that does not exist lists nothing.
        $stale = [];

        foreach ($disk->listContents('widget-uploads', true) as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $modified = $item->lastModified()
                ?? (int) rescue(fn () => $disk->lastModified($item->path()), 0, false);

            if ($modified >= $cutoff) {
                continue;
            }

            $stale[$item->path()] = $item->fileSize();

            if (count($stale) >= $limit) {
                break;
            }
        }

        if ($stale === []) {
            return ['files' => 0, 'bytes' => 0];
        }

        // An upload that did become a message is covered by the retention
        // sweep above, on that message's own clock.
        $referenced = Message::whereIn('attachment', array_keys($stale))->pluck('attachment')->all();
        $orphans = array_diff(array_keys($stale), $referenced);

        $files = 0;
        $bytes = 0;

        foreach ($orphans as $path) {
            $size = $this->deleteFile($path, $dryRun, $stale[$path]);

            if ($size === null) {
                continue;
            }

            $files++;
            $bytes += $size;
        }

        // Empty folders are a local-disk thing; a bucket has none to tidy.
        if (! $dryRun && MediaStorage::isLocalDisk(MediaStorage::diskName())) {
            foreach ($disk->directories('widget-uploads') as $directory) {
                if ($disk->allFiles($directory) === []) {
                    $disk->deleteDirectory($directory);
                }
            }
        }

        $this->line(sprintf(
            '  widget uploads: %d orphan(s) older than %dh, %s',
            $files,
            $ttlHours,
            $this->humanBytes($bytes),
        ));

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** Size of the file that was (or would be) deleted, or null if it was already gone. */
    private function deleteFile(string $path, bool $dryRun, ?int $knownSize = null): ?int
    {
        $disk = MediaStorage::disk();

        // On object storage exists() and size() are each a round trip to the
        // bucket, for up to a thousand files a pass. The size is already known
        // (recorded on the message, or carried by the listing) and deleting a
        // key that is already gone is not an error there, so both checks go.
        if (! MediaStorage::isLocalDisk(MediaStorage::diskName())) {
            if (! $dryRun) {
                $disk->delete($path);
            }

            return $knownSize ?? 0;
        }

        if (! $disk->exists($path)) {
            return null;
        }

        $size = (int) rescue(fn () => $disk->size($path), 0, false);

        if (! $dryRun) {
            $disk->delete($path);
        }

        return $size;
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $unit = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return sprintf($unit === 0 ? '%d %s' : '%.1f %s', $value, $units[$unit]);
    }
}
