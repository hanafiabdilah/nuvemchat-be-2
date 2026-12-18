<?php

namespace App\Services\Conversation;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status;
use App\Events\ConversationTakenOver;
use App\Events\ConversationUpdated;
use App\Http\Controllers\Api\ConversationController;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\User;
use App\Observers\ConversationObserver;
use App\Services\Messaging\MessagingWindow;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Open a closed conversation again, by hand.
 *
 * The automatic half of this already existed: a contact who writes again a
 * minute after being closed is sent back to the agent who was helping them
 * (see LastAgentRouter). What was missing is the case where the *agent* is the
 * one who notices — they closed the thread too early, or the customer said one
 * more thing on the phone — and had no way back in.
 *
 * It used to borrow the routing's switch and tolerance, and that turned out to
 * be the wrong coupling (Dec 2026): the tolerance exists because the routing
 * decides *without a person* whether a new message is the same visit, so it
 * has to be short. Reopening is a person deciding exactly that while reading
 * the thread, and a clock on top of their judgement protects nobody — it only
 * refused the agent who noticed a day later. So the button now answers to
 * its own rules:
 *
 *   - the `conversations.reopen` permission (on the route) — how a workspace
 *     that wants "closed means closed" takes it away;
 *   - only the contact's **latest** conversation on the connection, so an old
 *     thread is never reopened over a newer one and the history stays in order;
 *   - on channels with a reply window (WhatsApp Official, TikTok), only while
 *     the window is still open. Past it the agent could not write anything but
 *     a template, and the scheduler that closes expired windows would resolve
 *     the thread again within the minute.
 *
 * ⚠️ The SPA mirrors the window part in `lib/reopenWindow.ts` so it can draw
 * the button without asking the server. Whether a newer or another open thread
 * exists is the server's alone — the endpoint re-checks everything under a
 * lock, because a colleague can open a thread with the same contact between the
 * render and the click.
 */
class ConversationReopen
{
    /**
     * Code for the note left in the thread. Always written, even when the same
     * agent reopens their own conversation: a thread that was closed and is
     * open again with no explanation reads like the resolution never happened.
     */
    public const INFO_REOPENED = 'conversation_reopened';

    /** Groups have no assignee and e-mail is a shared inbox — nothing to return to. */
    public const BLOCKED_CHANNEL = 'channel_not_supported';

    /** Already open — a colleague got there first, or this is a stale screen. */
    public const BLOCKED_NOT_RESOLVED = 'conversation_not_resolved';

    /**
     * The channel's reply window closed (WhatsApp Official, TikTok). Same code
     * the send endpoints answer with, because it is the same fact.
     */
    public const BLOCKED_WINDOW_CLOSED = 'messaging_window_closed';

    /**
     * This contact already has a live thread on this connection — usually
     * because they wrote back and the routing opened one. Reopening would give
     * one person two inboxes and split the next answer between them.
     */
    public const BLOCKED_ALREADY_OPEN = 'conversation_already_open';

    /**
     * A newer conversation with this contact exists on this connection. Only
     * the latest one may come back: reopening an older thread over a newer one
     * scatters one customer's history across rows out of order.
     */
    public const BLOCKED_NOT_LATEST = 'conversation_not_latest';

    /**
     * Whether this thread may be reopened right now, and until when.
     *
     * @param  bool  $includeOtherThreads  Skip the two queries about the contact's
     *                                     other threads (open / newer) on paths that
     *                                     only need the rest — the endpoint re-runs
     *                                     them under the lock anyway.
     */
    public static function check(Conversation $conversation, bool $includeOtherThreads = true): ReopenCheck
    {
        $connection = $conversation->connection;

        // Same exclusions as the automatic routing: a group is not "a contact
        // who came back" and nobody owns it, and e-mail is a shared inbox that
        // never had an assignee to hand the thread back to.
        if (! $connection instanceof Connection || $conversation->isGroup() || $connection->channel === Channel::Email) {
            return ReopenCheck::refuse(self::BLOCKED_CHANNEL);
        }

        if ($conversation->status !== Status::Resolved) {
            return ReopenCheck::refuse(self::BLOCKED_NOT_RESOLVED);
        }

        // Null on channels without a window: nothing runs out there.
        $deadline = MessagingWindow::closesAt($conversation);

        if (MessagingWindow::appliesTo($conversation) && ! MessagingWindow::isOpen($conversation)) {
            return ReopenCheck::refuse(self::BLOCKED_WINDOW_CLOSED, $deadline);
        }

        if ($includeOtherThreads) {
            // Open first: when the contact is live in another thread, that is
            // where the agent should go, and it is the more useful answer.
            if ($open = self::openThreadFor($conversation)) {
                return ReopenCheck::refuse(self::BLOCKED_ALREADY_OPEN, $deadline, $open);
            }

            if ($newer = self::newerThreadFor($conversation)) {
                return ReopenCheck::refuse(self::BLOCKED_NOT_LATEST, $deadline, $newer);
            }
        }

        return ReopenCheck::allow($deadline);
    }

    /**
     * Reopen the thread and hand it to whoever asked.
     *
     * Returns the same check the button drew itself from — `allowed` false
     * means nothing was written and `reason` says what the endpoint should
     * answer. Everything is re-read under a lock: the render that enabled the
     * button is at least one round trip old, and in that time the window can
     * have run out or a colleague can have opened a thread with this contact.
     */
    public static function reopen(Conversation $conversation, User $actor): ReopenCheck
    {
        // One reopen at a time per contact+connection. The row lock below only
        // protects *this* thread; two agents reopening two different closed
        // threads of the same contact would each find no open thread and both
        // win. This is the only shared thing between them.
        $lock = Cache::lock("conversation-reopen:{$conversation->connection_id}:{$conversation->contact_id}", 10);

        if (! $lock->get()) {
            return ReopenCheck::refuse(self::BLOCKED_ALREADY_OPEN);
        }

        // Captured inside the transaction, from the row as it stood before the
        // new assignee was written: after the save there is no "before" left to
        // read, and the caller's own instance may already be stale.
        $previousAgentId = null;

        try {
            $check = DB::transaction(function () use ($conversation, $actor, &$previousAgentId) {
                $locked = Conversation::query()
                    ->with('connection')
                    ->lockForUpdate()
                    ->find($conversation->id);

                if (! $locked) {
                    return ReopenCheck::refuse(self::BLOCKED_NOT_RESOLVED);
                }

                $check = self::check($locked);

                if (! $check->allowed) {
                    return $check;
                }

                $previousAgentId = $locked->user_id === null ? null : (int) $locked->user_id;

                $locked->status = Status::Active;
                $locked->user_id = $actor->id;
                // Assigned by definition: nothing is waiting to be picked up.
                $locked->needs_human = false;
                // Cleared, not kept. `resolved_at` is what statistics read as
                // "this conversation was closed at", and a thread that is open
                // again was not. The trade is real — a reopen removes the old
                // closure from the period it happened in — but a row that is
                // Active while claiming a resolution time is a worse lie, and
                // markResolved() stamps a fresh one the next time it closes.
                $locked->resolved_at = null;
                $locked->resolved_by_user_id = null;

                // The automatic "resolved → active" note is suppressed because
                // the note written below says more: it names who reopened it,
                // which the transition only implies. Two notes for one click is
                // noise — the same reason accept() suppresses it.
                ConversationObserver::withoutStatusNote(fn () => $locked->save());

                return ReopenCheck::allow($check->deadline);
            });
        } finally {
            $lock->release();
        }

        if (! $check->allowed) {
            return $check;
        }

        // The caller's instance is now behind the row that was just written.
        $conversation->refresh()->load(['connection', 'contact', 'agent']);

        $previousAgent = self::previousAgent($previousAgentId, $actor);

        SystemMessage::info(
            $conversation,
            "{$actor->name} reopened this conversation.",
            self::INFO_REOPENED,
            ['by' => $actor->name],
        );

        // A second note, and only when somebody actually lost the thread. The
        // reopen note already names the agent who now holds it, so repeating
        // "X took this conversation" under it would say nothing new — unless
        // the thread was another agent's, which is the one fact the person who
        // closed it needs to find when they come back to it.
        if ($previousAgent) {
            SystemMessage::info(
                $conversation,
                "{$actor->name} took over this conversation from {$previousAgent->name}.",
                ConversationController::INFO_TAKEN_OVER,
                ['from' => $previousAgent->name, 'to' => $actor->name],
            );
        }

        broadcast(new ConversationUpdated($conversation));

        // Same event the Take over button fires, for the same reader: the agent
        // who is no longer holding this thread.
        if ($previousAgent) {
            broadcast(new ConversationTakenOver($conversation, $previousAgent, $actor));
        }

        Log::info('Conversation reopened', [
            'conversation_id' => $conversation->id,
            'connection_id' => $conversation->connection_id,
            'tenant_id' => $conversation->connection?->tenant_id,
            // Ids, not names: names change and only the id joins back.
            'actor_id' => $actor->id,
            'from_user_id' => $previousAgent?->id,
        ]);

        return $check;
    }

    /**
     * The agent this thread is being taken from, or null when it is nobody's
     * loss — it was unassigned, or it is the same person reopening their own.
     */
    private static function previousAgent(?int $previousId, User $actor): ?User
    {
        if ($previousId === null || (int) $previousId === (int) $actor->id) {
            return null;
        }

        return User::find($previousId);
    }

    /**
     * Another live thread with this contact on this connection, if there is one.
     *
     * This is the guarantee that one contact never has two inboxes open at
     * once: every other path already refuses (the webhook handlers reuse an
     * open thread, POST /conversations answers 409, the outbound resolver
     * continues the existing one), and reopening was the one door left.
     */
    public static function openThreadFor(Conversation $conversation): ?Conversation
    {
        return Conversation::query()
            ->where('connection_id', $conversation->connection_id)
            ->where('contact_id', $conversation->contact_id)
            ->where('id', '!=', $conversation->id)
            ->whereIn('status', OutboundConversationResolver::OPEN_STATUSES)
            ->latest('id')
            ->first();
    }

    /**
     * The contact's most recent conversation on this connection, when it is
     * not this one.
     */
    public static function newerThreadFor(Conversation $conversation): ?Conversation
    {
        return Conversation::query()
            ->where('connection_id', $conversation->connection_id)
            ->where('contact_id', $conversation->contact_id)
            ->where('id', '>', $conversation->id)
            ->latest('id')
            ->first();
    }
}
