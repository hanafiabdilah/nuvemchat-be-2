<?php

use App\Support\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The hour the platform keeps. One zone for every market on purpose — the
// reasoning, and what it costs a country on the other side of the world, is
// written out at config/markets.php.
$platformTimezone = config('markets.scheduler_timezone');

// The scheduler proving it is running at all. Everything else on this page is
// downstream of it, so when this one goes quiet the Back Office health page can
// say "the scheduler is down" instead of reporting nine separate failures.
Schedule::call(fn () => Heartbeat::ping('scheduler'))
    ->everyMinute()
    ->name('heartbeat')
    ->withoutOverlapping();

// Schedule Instagram token refresh daily
Schedule::command('instagram:refresh-tokens --days-before=7')
    ->daily()
    ->at('02:00')
    ->timezone($platformTimezone)
    ->onSuccess(function () {
        info('Instagram token refresh completed successfully');
    })
    ->onFailure(function () {
        logger()->error('Instagram token refresh failed');
    });

// TikTok access tokens only live ~24h (refresh tokens ~30 days): refresh hourly,
// well ahead of expiry, so sends never hit a dead token mid-conversation.
Schedule::command('tiktok:refresh-tokens --minutes-before=120')
    ->hourly()
    ->onFailure(function () {
        logger()->error('TikTok token refresh failed');
    });

// Reactively detect WhatsApp connections whose access_token has been revoked
// (e.g. user removed app from Facebook Settings). Catches revocations missed
// by the deauth webhook or where signed_request user_id could not be matched.
Schedule::command('whatsapp:validate-tokens')
    ->hourly()
    ->onFailure(function () {
        logger()->error('WhatsApp token validation failed');
    });

// Queue an inbox pull for each active email connection. Each connection keeps
// its own cursor in connections.last_seen_uid, so this does not rescan the
// mailbox, and SyncEmailInbox is unique-per-connection.
// The overlap lock is capped at 5 minutes: withoutOverlapping() defaults to 24h,
// so a run killed mid-flight (OOM on a large first sync) would otherwise block
// every later tick for a full day and silently stop all email sync.
Schedule::command('email:fetch')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(function () {
        logger()->error('Email inbox fetch failed');
    });

// Payment nodes: confirm charges whose webhook never arrived and expire the
// unpaid ones. Every minute because somebody may be sitting in the chat having
// just paid — each pass is capped, and one that finds nothing is two indexed
// queries. Without it a flow can wait on a payment forever.
// WhatsApp calls answered in the dashboard: closes the ones a lost webhook or
// a closed tab left open, so nobody is shown "on a call" forever.
Schedule::command('calls:sweep')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Call sweep failed'));

Schedule::command('flow-payments:sync')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Flow payment sync failed'));

// Invoice nodes: the same net for notas fiscais — confirm authorizations whose
// webhook never arrived, release flows whose deadline passed, and keep
// following invoices the flow stopped waiting for.
Schedule::command('flow-invoices:sync')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Flow invoice sync failed'));

// Close conversations whose channel reply window has run out (WhatsApp Official
// 24h, TikTok 48h): they leave an info note in the thread and move to Resolved,
// so the Active column only holds work an agent can actually answer. Capped per
// pass — the first run on an old inbox has a lot to catch up on.
Schedule::command('conversations:close-expired-windows')
    ->hourly()
    ->withoutOverlapping(10)
    ->onFailure(function () {
        logger()->error('Expired messaging window sweep failed');
    });

// --- Media retention -----------------------------------------------------

// Delete message media past its retention window (group 30d / private 90d by
// default — config/media.php). Hourly rather than daily on purpose: each pass
// is capped, so a large backlog drains steadily in the background instead of
// one nightly run holding a worker for an hour. Once drained, a pass that
// finds nothing costs two indexed queries.
// Every file a workspace stores counts against its storage, and a full
// storage refuses uploads (flows, campaigns, the API, chat attachments). The
// owner is warned on WhatsApp at 80%, 95% and full — once per level.
Schedule::command('storage:check-alerts')
    ->hourlyAt(55)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Storage alerts failed'));

Schedule::command('media:purge')
    ->hourlyAt(50)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Media purge failed'));

// --- Billing -------------------------------------------------------------

// Generate fresh Pix charges a few days before period end (pix isn't auto-debited).
Schedule::command('billing:pix-generate --days-before=3')
    ->dailyAt('08:00')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('Pix renewal charge generation failed'));

// ⚠️ Card renewal. This is the whole clock: the payment service holds a stored
// card and charges it when asked, and nothing else asks. If this stops running,
// no card subscription renews and every one of them lapses quietly. Hourly so a
// charge is picked up within the hour it falls due; a *refused* one is retried
// at most once a day, on the same invoice (RenewalRetry), so a temporary decline
// (no funds this morning) gets four tries before the period ends without ever
// being charged twice or hammered every hour.
Schedule::command('billing:charge-renewals --days-before=3')
    ->hourly()
    ->onFailure(fn () => logger()->error('Card renewal charge run failed'));

// Remind owners the day before their subscription falls due. Runs after pix-generate
// so a fresh pix charge already exists when the reminder goes out.
Schedule::command('billing:send-due-reminders --days-before=1')
    ->dailyAt('09:00')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('Due reminder dispatch failed'));

// Advance overdue subscriptions: past_due → grace → suspended; expire stale pix.
// Runs at :20 so the renewal charge above (on the hour) has already extended
// anyone who paid — suspending a payer because we checked first is the one
// ordering mistake here that reaches a customer.
Schedule::command('billing:process-overdue')
    ->hourlyAt(20)
    ->onFailure(fn () => logger()->error('Overdue subscription processing failed'));

// Broad safety net: reconcile in-flight pix charges once a day, for the webhook
// deliveries that were abandoned after the retry ladder gave up.
Schedule::command('billing:reconcile')
    ->dailyAt('03:00')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('Billing reconciliation failed'));

// --- API Way (ProxyBR partner) -------------------------------------------

// ProxyBR has NO grace period: renew, for free, the instances that serve a
// connection, a few days before they expire.
Schedule::command('apiway:renew --days-before=3')
    ->dailyAt('08:30')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('API Way renewal pass failed'));

// Mirror ProxyBR's hourly revoke cron (runs at :20, after theirs likely fired):
// expire overdue rows, release connections, reconcile partner state.
Schedule::command('apiway:sync')
    ->hourlyAt(20)
    ->onFailure(fn () => logger()->error('API Way sync failed'));

// A number unlinked from the phone (or logged out by WhatsApp) used to stay
// "connected" until somebody pressed "check status". The core's session events
// usually tell us first (SyncApiwayConnectionStatus); this pass catches the
// ones that never arrive.
Schedule::command('apiway:sync-connection-status')
    ->everyTwoMinutes()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('API Way connection status sync failed'));

// People who signed up a day ago and have not activated a plan get one message
// from us (Back Office → Prospects). Hourly, and only in their daytime.
Schedule::command('prospects:send-recovery')
    ->hourlyAt(10)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Prospect recovery messages failed'));

// The new-leads summaries people asked for on their own WhatsApp (Settings →
// Notifications): hourly ones every hour, daily ones at 08:00 workspace time.
Schedule::command('alerts:lead-summary')
    ->hourly()
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Lead summary alerts failed'));

// What each connected Meta ad account spent per ad per day (Statistics →
// Sales: ad spend, cost per lead, ROAS). Hourly over the last three days —
// Meta keeps adjusting recent costs — at :40, clear of the other hourly runs.
Schedule::command('meta-ads:sync')
    ->hourlyAt(40)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Meta Ads sync failed'));

// The operation summary (ad spend, leads, sales, ROAS) people asked for on
// their own WhatsApp: daily at 08:00 workspace time, weekly on Mondays.
Schedule::command('alerts:ads-summary')
    ->hourlyAt(5)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Ads summary alerts failed'));

// Messages the API Way core held in its anti-ban queue (a 202 instead of a
// WhatsApp id): read its send log and tell the thread whether they went out.
// Capped at 5 minutes like the other per-minute passes, so a run killed
// mid-flight does not hold the lock for a day.
Schedule::command('apiway:sync-send-queue')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('API Way send queue sync failed'));

// --- Virtual numbers (API Way) -------------------------------------------

// Charge the coming month of every rented number to the tenant's balance —
// and delete the ones nobody can pay for. There is no upstream renew call: an
// API Way number renews itself and bills the platform on renews_at, so missing
// this window does not lose the number, it buys another month of it with the
// platform's money.
Schedule::command('numbers:renew --days-before=3')
    ->dailyAt('08:45')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('Virtual number renewal pass failed'));

// Reconcile with the account: renewal dates, numbers cancelled upstream,
// purchases that timed out (adopted or refunded), and numbers we are billed for
// that no workspace owns.
Schedule::command('numbers:sync')
    ->hourlyAt(35)
    ->onFailure(fn () => logger()->error('Virtual number sync failed'));

// --- Amazon SES (e-mail campaigns) --------------------------------------

// SES's verdict on sender domains still waiting for their DKIM records, plus a
// daily re-check of verified ones (a removed record unverifies a domain).
Schedule::command('email-domains:sync')
    ->hourlyAt(25)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('E-mail sender domain sync failed'));

// --- Feed Spark ----------------------------------------------------------

// Credit debited from a workspace's balance and sent to Feed Spark, still
// unconfirmed because Feed Spark did not answer for longer than the job's own
// retries. Repeated with the same reference, which never credits twice.
Schedule::command('feed-spark:retry-transfers')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->onFailure(fn () => logger()->error('Feed Spark transfer retry pass failed'));

// --- Gallery storage -----------------------------------------------------

// Charge the coming month of every rented gigabyte of library space, and end
// the rentals nobody can pay for. Gentler than the two passes above by design:
// the deadline takes the allowance away and never a file, so the worst outcome
// is a library that stops accepting uploads until somebody tops up.
Schedule::command('gallery:renew --days-before=3')
    ->dailyAt('08:50')
    ->timezone($platformTimezone)
    ->onFailure(fn () => logger()->error('Gallery storage renewal pass failed'));

// --- Broadcasts ----------------------------------------------------------

// Start campaigns whose scheduled time has come, and revive any whose pump job
// died with its worker (the pump does not retry — a retried batch would re-send
// messages people already got, so recovery has to be deliberate).
// withoutOverlapping is capped at 5 minutes for the same reason email:fetch is:
// a run killed mid-flight must not hold the lock for the default 24 hours and
// silently freeze every campaign on the platform.
Schedule::command('broadcasts:tick')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Broadcast tick failed'));

// Incidents: start the scheduled ones, end the ones whose time ran out, warn
// before they do, and revive paced sends whose pump died. Every minute, since
// a scheduled maintenance window is announced to the minute.
Schedule::command('incidents:tick')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Incident tick failed'));

// AI reports: queue the resolved conversations the observer did not (bulk
// resolutions, a worker that died, a balance that was empty at the time),
// and revive "Analisar agora" runs whose worker died mid-reading. Every ten
// minutes: a stuck run is somebody waiting on a progress bar.
Schedule::command('insights:sweep')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Insights sweep failed'));

// Fire Instagram posts whose scheduled time has come, and re-dispatch any whose
// publish chain died mid-flight. Both halves are idempotent: the job claims the
// post before doing anything, and the publisher reuses containers it already
// created rather than building new ones.
Schedule::command('instagram:publish-scheduled')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('Instagram scheduled publish failed'));

// TikTok posts: fire the due schedules (TikTok has no scheduler on this API)
// and revive publish chains whose worker died.
Schedule::command('tiktok:publish-scheduled')
    ->when(fn () => \App\Services\Social\SocialFeatures::enabled('tiktok'))
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('TikTok scheduled publish failed'));

// Re-dispatch YouTube uploads whose worker died. Nothing is fired on a timer
// here: a scheduled video is uploaded straight away with `publishAt`, and
// YouTube makes it public itself.
Schedule::command('youtube:revive-uploads')
    ->when(fn () => \App\Services\Social\SocialFeatures::enabled('youtube'))
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('YouTube upload revival failed'));

// CRM task reminders whose time has come.
Schedule::command('crm:task-reminders')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->onFailure(fn () => logger()->error('CRM task reminders failed'));

// Lead scores that time alone moves ("wrote within 7 days"), and tags put on
// customers from the inbox. Only workspaces with lead scoring on.
Schedule::command('crm:score-leads')
    ->hourly()
    ->withoutOverlapping(55)
    ->onFailure(fn () => logger()->error('CRM lead scoring failed'));

// CRM automations about time passing (stale deals, idle leads, overdue tasks):
// no save announces those. Each record is claimed once per occurrence, so the
// pass can run often.
Schedule::command('crm:automations-scan')
    ->everyTenMinutes()
    ->withoutOverlapping(9)
    ->onFailure(fn () => logger()->error('CRM automation scan failed'));

// Channel contacts without a CRM customer: the contact book from before the
// CRM, worked through in batches, and anything created without model events.
Schedule::command('crm:link-contacts')
    ->hourly()
    ->withoutOverlapping(55)
    ->onFailure(fn () => logger()->error('CRM contact linking failed'));

// Mobile push tokens of phones that stopped opening the app (docs/mobile-push.md).
Schedule::command('push:prune-devices')
    ->dailyAt('04:20')
    ->timezone($platformTimezone)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->error('Push device prune failed'));

// Workspaces whose AI hub account could not be opened on a live request (the
// hub unreachable) get one here. No-op while per-workspace accounts are off.
Schedule::command('ai-hub:provision-accounts')
    ->hourlyAt(25)
    ->withoutOverlapping(30)
    ->onFailure(fn () => logger()->warning('AI hub account provisioning left workspaces without an account'));
