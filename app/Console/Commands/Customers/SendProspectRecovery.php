<?php

namespace App\Console\Commands\Customers;

use App\Services\Customers\Prospects;
use App\Support\Heartbeat;
use Illuminate\Console\Command;

class SendProspectRecovery extends Command
{
    protected $signature = 'prospects:send-recovery {--limit=50 : Most people to write to in one run} {--dry-run}';

    protected $description = 'Write once to people who signed up a day ago and have not activated a plan';

    public function handle(Prospects $prospects): int
    {
        Heartbeat::ping('prospects:send-recovery');

        $due = $prospects->awaitingMessage()
            ->with(['user', 'market'])
            ->orderBy('tenants.id')
            ->get()
            // Filtered before the limit: people asleep must not take the places
            // of people awake.
            ->filter(fn ($tenant) => $prospects->isDaytimeFor($tenant))
            ->take((int) $this->option('limit'));

        $sent = 0;

        foreach ($due as $tenant) {
            if ($this->option('dry-run')) {
                $this->line("Would write to tenant #{$tenant->id}");

                continue;
            }

            $sent += $prospects->sendAutomatic($tenant) ? 1 : 0;
        }

        $this->info("{$due->count()} prospect(s) due; queued {$sent} message(s).");

        return self::SUCCESS;
    }
}
