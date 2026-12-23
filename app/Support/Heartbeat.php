<?php

namespace App\Support;

use App\Models\SystemHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * "I ran." One line at the end of every background process that matters.
 *
 * The platform's moving parts are mostly not HTTP: the Discord gateway daemon,
 * the queue workers, the scheduler's renewals and purges. When one stops, the
 * product carries on looking healthy and the failure surfaces days later as a
 * support ticket — an API Way subscription that missed its renewal window is
 * revoked permanently by ProxyBR, and nothing in the panel ever said so.
 *
 * Each process declares an expected interval here, which is what turns a
 * timestamp into a verdict: without one, a reader is left guessing whether
 * "last ran 40 minutes ago" is fine (hourly job) or an outage (30s daemon).
 */
class Heartbeat
{
    /**
     * name => [label, expected interval in seconds, why it matters]
     *
     * A process missing from this list can still ping — it simply shows up
     * unclassified rather than being silently dropped.
     */
    public const PROCESSES = [
        'scheduler' => ['Scheduler', 120, 'Runs every scheduled command. If this is down, everything below is too.'],
        'queue:default' => ['Queue worker (default)', 300, 'Broadcasts events, downloads inbound media, sends receipts.'],
        'queue:broadcasts' => ['Broadcast worker', 300, 'Pumps campaign sends. Campaigns stall without it.'],
        'discord:gateway' => ['Discord gateway', 90, 'The only way Discord DMs arrive — Discord has no message webhook.'],
        'broadcasts:tick' => ['Broadcast watchdog', 180, 'Starts scheduled campaigns and revives stalled ones.'],
        'insights:sweep' => ['AI reports sweep', 1800, 'Queues the AI-report analysis of resolved conversations the observer missed, and revives "Analisar agora" runs whose worker died. Without it a stuck run never finishes.'],
        'incidents:tick' => ['Incident watchdog', 180, 'Starts scheduled incidents, ends expired ones and revives their paced sends. Without it an incident never ends on its own.'],
        'crm:task-reminders' => ['CRM task reminders', 180, 'Tells people their tasks are due. Without it no reminder ever goes out.'],
        'crm:score-leads' => ['CRM lead scoring', 7200, 'Keeps lead scores current where a rule depends on time. Only does work for workspaces with scoring on.'],
        'crm:automations-scan' => ['CRM automations (time-based)', 1800, 'Starts the CRM automations about time passing — stale deals, idle leads, overdue tasks. Without it those automations never run.'],
        'crm:link-contacts' => ['CRM contact linking', 7200, 'Gives channel contacts created outside the usual path their CRM customer.'],
        'media:purge' => ['Media purge', 7200, 'Deletes expired media. Storage only grows without it.'],
        'storage:check-alerts' => ['Storage alerts', 7200, 'Warns owners on WhatsApp at 80%, 95% and full storage. Without it the first sign is an upload refused mid-automation.'],
        'billing:charge-renewals' => ['Card renewal charge', 7200, 'The only thing that renews a card subscription. Nothing else charges the stored card, so every card plan lapses silently without it.'],
        'apiway:renew' => ['API Way renewal', 7200, 'ProxyBR gives no grace period — a missed renewal is a permanent revoke.'],
        'apiway:sync' => ['API Way sync', 7200, 'Expires and releases instances whose subscription ended.'],
        'prospects:send-recovery' => ['Prospect recovery', 7200, 'Writes to people who signed up a day ago and have not activated a plan. Without it they only hear from us if somebody sends the message by hand.'],
        'alerts:lead-summary' => ['Lead summary alerts', 7200, 'Sends the hourly and daily new-leads summaries people asked for on WhatsApp.'],
        'alerts:ads-summary' => ['Ads summary alerts', 7200, 'Sends the daily and weekly ad spend / ROAS summaries people asked for on WhatsApp.'],
        'meta-ads:sync' => ['Meta Ads sync', 7200, 'Reads what each connected ad account spent per ad. Without it ad spend and ROAS in Statistics stop moving.'],
        'apiway:sync-connection-status' => ['API Way connection status', 600, 'Notices numbers unlinked from the phone or logged out by WhatsApp. Without it the Connections page keeps saying "connected" until someone checks by hand.'],
        'apiway:sync-send-queue' => ['API Way send queue', 300, 'Follows WhatsApp messages API Way held in its send queue. Without it they read "in queue" forever, even after they went out or failed.'],
        'numbers:renew' => ['Virtual number renewal', 90000, 'Charges rented numbers and cancels unpaid ones before API Way bills us again.'],
        'numbers:sync' => ['Virtual number sync', 7200, 'Refreshes renewal dates and finds numbers we pay for that nobody owns.'],
        'email-domains:sync' => ['E-mail sender domains', 7200, 'Reads Amazon SES\'s verdict on sender domains. Without it a domain the customer already set up never turns verified, and its campaigns keep going through SMTP.'],
        'emails:fetch' => ['Email inbox sync', 900, 'IMAP polling. Without it, e-mail conversations stop arriving.'],
        'gallery:renew' => ['Gallery storage renewal', 90000, 'Charges rented library space. Silently free storage if it stops.'],
        'calls:sweep' => ['WhatsApp call sweep', 180, 'Ends calls whose webhook or answering browser went silent. Without it an agent can stay "on a call" forever and is never rung again.'],
        'flow-payments:sync' => ['Flow payment sync', 180, 'Confirms Pix payments whose webhook never arrived and expires unpaid ones. Without it a flow can wait on a payment forever.'],
        'flow-invoices:sync' => ['Flow invoice sync', 180, 'Confirms notas fiscais whose webhook never arrived and releases flows past their deadline. Without it a flow can wait on an invoice forever.'],
        // Runs on the VPS host (backup-offsite.sh via cron), reported through `php artisan ops:heartbeat`.
        'db-backup:offsite' => ['Database backup (off-site)', 90000, 'Daily database dump copied off this server. Without it every copy lives on the same disk as the database.'],
    ];

    /**
     * Record that $name is alive right now.
     *
     * Never throws: a monitoring write must not be able to take down the thing
     * it is monitoring. A failed ping degrades to "looks dead", which is the
     * safe direction to be wrong in.
     */
    public static function ping(string $name, array $meta = []): void
    {
        try {
            SystemHeartbeat::updateOrCreate(
                ['name' => $name],
                ['beat_at' => now(), 'meta' => $meta ?: null],
            );
        } catch (\Throwable $e) {
            Log::warning('Heartbeat: could not record beat', [
                'name' => $name,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ping at most once per $everySeconds.
     *
     * For processes that would otherwise write on every unit of work — a queue
     * worker chewing through a backlog would turn one row into thousands of
     * writes a minute, which is a strange way to pay for a liveness check.
     */
    public static function throttledPing(string $name, int $everySeconds = 60, array $meta = []): void
    {
        $key = "heartbeat:throttle:{$name}";

        if (Cache::get($key) !== null) {
            return;
        }

        Cache::put($key, true, $everySeconds);
        self::ping($name, $meta);
    }

    /** Seconds after which a process is considered late. */
    public static function expectedInterval(string $name): ?int
    {
        return self::PROCESSES[$name][1] ?? null;
    }

    /**
     * ok | late | down | unknown.
     *
     * `late` is one missed interval — normal jitter under load. `down` is three,
     * which no healthy process reaches. `unknown` means it has never pinged:
     * either it was never deployed, or it has been dead since before this table
     * existed, and those two are not distinguishable from here.
     */
    public static function verdict(?\Illuminate\Support\Carbon $beatAt, ?int $expected): string
    {
        if ($beatAt === null || $expected === null) {
            return 'unknown';
        }

        $age = $beatAt->diffInSeconds(now());

        return match (true) {
            $age <= $expected => 'ok',
            $age <= $expected * 3 => 'late',
            default => 'down',
        };
    }
}
