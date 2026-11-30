<?php

namespace App\Console\Commands\Contact;

use App\Models\Connection;
use App\Services\Contact\ContactConnections;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Fill in which connections contacts belong to.
 *
 * Without `--connection`, from the conversations that exist — the same pass the
 * migration runs. Run it once more after the deploy that adds the table: a
 * contact created by the old code while the new one was starting has no link.
 *
 * With `--connection`, `--from` and `--to`, hands that connection the contacts
 * that belong to none and were created in the window. That is a phone-book sync
 * from before the table existed: it left no conversation to read the connection
 * from, only the minute it ran in. Always look at `--dry-run` first — a window
 * wider than the sync takes in contacts that came from somewhere else.
 */
class LinkConnections extends Command
{
    protected $signature = 'contacts:link-connections
        {--tenant= : Only this workspace}
        {--connection= : Give this connection the contacts that belong to none}
        {--from= : Start of the window they were created in (UTC)}
        {--to= : End of the window (UTC)}
        {--dry-run : Count without writing}';

    protected $description = 'Link contacts to the connections they belong to';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $verb = $dryRun ? 'would be added' : 'added';

        if (! $this->option('connection')) {
            $tenant = $this->option('tenant') ? (int) $this->option('tenant') : null;
            $count = ContactConnections::backfill($tenant, $dryRun);
            $this->info("{$count} link(s) {$verb} from existing conversations.");

            return self::SUCCESS;
        }

        $connection = Connection::find((int) $this->option('connection'));

        if (! $connection) {
            $this->error('There is no such connection.');

            return self::FAILURE;
        }

        if ($this->option('tenant') && (int) $this->option('tenant') !== (int) $connection->tenant_id) {
            $this->error("That connection belongs to workspace {$connection->tenant_id}.");

            return self::FAILURE;
        }

        if (! $this->option('from') || ! $this->option('to')) {
            $this->error('Give --from and --to: the window the contacts were created in.');

            return self::FAILURE;
        }

        try {
            $from = Carbon::parse($this->option('from'), 'UTC');
            $to = Carbon::parse($this->option('to'), 'UTC');
        } catch (Throwable) {
            $this->error('--from and --to must be dates, such as "2026-11-27 19:54:00".');

            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->error('--from must come before --to.');

            return self::FAILURE;
        }

        $count = ContactConnections::adopt($connection, $from, $to, $dryRun);
        $this->info("{$count} contact(s) {$verb} to \"{$connection->name}\" (#{$connection->id}).");

        return self::SUCCESS;
    }
}
