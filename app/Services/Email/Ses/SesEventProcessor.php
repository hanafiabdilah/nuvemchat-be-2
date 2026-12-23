<?php

namespace App\Services\Email\Ses;

use App\Enums\Broadcast\RecipientStatus;
use App\Events\BroadcastProgress;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\EmailSuppression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies one Amazon SES event (from the configuration set, via SNS) to the
 * campaign recipient it is about.
 *
 * The recipient is found by the tag we sent the e-mail with, not by SES's
 * message id: a Delivery can arrive before the send's own request has written
 * that id to our row. The id is the fallback for anything sent without tags.
 *
 * "First time" counters on the campaign (delivered, opened, clicked…) move
 * only when the recipient's own timestamp was still empty, so a retried SNS
 * delivery or the fifth open of the same e-mail never counts twice.
 */
class SesEventProcessor
{
    public function __construct(private CampaignEmailBilling $billing) {}

    /** @param  array<string, mixed>  $event */
    public function handle(array $event): void
    {
        $type = strtolower(str_replace(' ', '', (string) ($event['eventType'] ?? $event['notificationType'] ?? '')));
        $recipient = $this->recipientFor($event);

        if (! $recipient) {
            return;
        }

        $broadcast = $recipient->broadcast;

        if (! $broadcast) {
            return;
        }

        match ($type) {
            'delivery' => $this->first($recipient, $broadcast, 'delivered_at', 'delivered_count'),
            'open' => $this->engagement($recipient, $broadcast, 'opened_at', 'open_count', 'opened_count'),
            'click' => $this->engagement($recipient, $broadcast, 'clicked_at', 'click_count', 'clicked_count'),
            'bounce' => $this->bounce($recipient, $broadcast, (array) ($event['bounce'] ?? [])),
            'complaint' => $this->complaint($recipient, $broadcast, (array) ($event['complaint'] ?? [])),
            'reject', 'renderingfailure' => $this->rejected($recipient, $broadcast, $type, $event),
            default => null,
        };

        $this->announce($broadcast);
    }

    /** @param  array<string, mixed>  $event */
    private function recipientFor(array $event): ?BroadcastRecipient
    {
        $mail = (array) ($event['mail'] ?? []);
        $tags = (array) ($mail['tags'] ?? []);
        $id = (int) (($tags['recipient'][0] ?? null) ?: 0);

        if ($id > 0) {
            $recipient = BroadcastRecipient::with('broadcast')->find($id);
            $tenant = (int) ($tags['tenant'][0] ?? 0);

            if ($recipient && $recipient->broadcast && (int) $recipient->broadcast->tenant_id === $tenant) {
                return $recipient;
            }
        }

        $messageId = (string) ($mail['messageId'] ?? '');

        return $messageId === ''
            ? null
            : BroadcastRecipient::with('broadcast')->where('provider_message_id', $messageId)->first();
    }

    private function first(BroadcastRecipient $recipient, Broadcast $broadcast, string $column, string $counter): bool
    {
        $changed = BroadcastRecipient::query()
            ->whereKey($recipient->id)
            ->whereNull($column)
            ->update([$column => now()]);

        if ($changed > 0) {
            Broadcast::query()->whereKey($broadcast->id)->increment($counter);

            return true;
        }

        return false;
    }

    private function engagement(BroadcastRecipient $recipient, Broadcast $broadcast, string $column, string $count, string $counter): void
    {
        BroadcastRecipient::query()->whereKey($recipient->id)->increment($count);
        $this->first($recipient, $broadcast, $column, $counter);
    }

    /** @param  array<string, mixed>  $bounce */
    private function bounce(BroadcastRecipient $recipient, Broadcast $broadcast, array $bounce): void
    {
        $permanent = ($bounce['bounceType'] ?? '') === 'Permanent';

        if (! $permanent) {
            BroadcastRecipient::query()->whereKey($recipient->id)->whereNull('bounce_type')->update(['bounce_type' => 'transient']);

            return;
        }

        BroadcastRecipient::query()->whereKey($recipient->id)->update(['bounce_type' => 'permanent']);

        if ($this->first($recipient, $broadcast, 'bounced_at', 'bounced_count')) {
            $diagnostic = (string) ($bounce['bouncedRecipients'][0]['diagnosticCode'] ?? $bounce['bounceSubType'] ?? '');

            // Nobody, on any workspace, sends to a mailbox that does not exist.
            EmailSuppressions::add(null, (string) $recipient->address, EmailSuppression::HARD_BOUNCE, (int) $broadcast->id, $diagnostic ?: null);
            SesReputationGuard::evaluate((int) $broadcast->tenant_id);
        }
    }

    /** @param  array<string, mixed>  $complaint */
    private function complaint(BroadcastRecipient $recipient, Broadcast $broadcast, array $complaint): void
    {
        if ($this->first($recipient, $broadcast, 'complained_at', 'complained_count')) {
            EmailSuppressions::add(
                (int) $broadcast->tenant_id,
                (string) $recipient->address,
                EmailSuppression::COMPLAINT,
                (int) $broadcast->id,
                isset($complaint['complaintFeedbackType']) ? (string) $complaint['complaintFeedbackType'] : null,
            );
            SesReputationGuard::evaluate((int) $broadcast->tenant_id);
        }
    }

    /**
     * SES took the e-mail and then refused to send it (virus, broken template).
     * The row said sent; it was not.
     *
     * @param  array<string, mixed>  $event
     */
    private function rejected(BroadcastRecipient $recipient, Broadcast $broadcast, string $type, array $event): void
    {
        $changed = DB::transaction(function () use ($recipient, $type) {
            return BroadcastRecipient::query()
                ->whereKey($recipient->id)
                ->where('status', RecipientStatus::Sent)
                ->update([
                    'status' => RecipientStatus::Failed,
                    'error' => $type === 'reject'
                        ? 'This e-mail was refused before delivery (it may contain a blocked attachment)'
                        : 'This e-mail could not be prepared for sending',
                ]);
        });

        if ($changed === 0) {
            return;
        }

        Broadcast::query()->whereKey($broadcast->id)->update([
            'sent_count' => DB::raw('CASE WHEN sent_count > 0 THEN sent_count - 1 ELSE 0 END'),
            'failed_count' => DB::raw('failed_count + 1'),
        ]);

        if ($recipient->billing !== null && $broadcast->tenant) {
            $this->billing->release($broadcast->tenant, $recipient->billing);
        }

        Log::warning('SES: e-mail rejected after send', [
            'broadcast_id' => $broadcast->id,
            'recipient_id' => $recipient->id,
            'type' => $type,
            'reason' => $event['reject']['reason'] ?? $event['failure']['errorMessage'] ?? null,
        ]);
    }

    /** One progress push every few seconds, not one per open. */
    private function announce(Broadcast $broadcast): void
    {
        if (Cache::add("ses-progress:{$broadcast->id}", 1, 3)) {
            broadcast(new BroadcastProgress($broadcast->fresh()));
        }
    }
}
