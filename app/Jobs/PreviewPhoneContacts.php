<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Services\Contact\ApiwayAddressBook;
use App\Services\Contact\PhoneContactsPreview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * First half of "Import phone contacts": read the phone's address book and
 * work out what an import would do, without saving anything. The dashboard
 * polls for the result and shows it before anyone confirms.
 */
class PreviewPhoneContacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 290;

    public int $tries = 1;

    public function __construct(public int $connectionId) {}

    public function handle(PhoneContactsPreview $previews): void
    {
        $connection = Connection::find($this->connectionId);

        if (! $connection) {
            PhoneContactsPreview::forget($this->connectionId);

            return;
        }

        try {
            $preview = $previews->build($connection, ApiwayAddressBook::entries($connection));

            Log::info('PreviewPhoneContacts: ready', ['connection_id' => $connection->id] + $preview['counts']);
        } catch (Throwable $th) {
            Log::error('PreviewPhoneContacts: failed', [
                'connection_id' => $connection->id,
                'error' => $th->getMessage(),
            ]);

            PhoneContactsPreview::fail($connection->id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        if (PhoneContactsPreview::isRunning($this->connectionId)) {
            PhoneContactsPreview::fail($this->connectionId);
        }
    }
}
