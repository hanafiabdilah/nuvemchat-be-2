<?php

namespace App\Jobs;

use App\Exceptions\Billing\CreditExhaustedException;
use App\Exceptions\Insights\InsightReadingException;
use App\Models\Conversation;
use App\Services\Insights\ConversationAnalyzer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Read one resolved conversation for the AI reports.
 *
 * Queued, never inline: it is a model call, and it runs when a conversation is
 * resolved — the click that closes a chat must not wait on it.
 *
 * Two tries, minutes apart: a hub hiccup is worth one more attempt, but each
 * attempt is a paid run, and a conversation the analyst cannot read twice is
 * recorded as failed rather than paid for forever. An empty balance is not a
 * failure — the hourly sweep picks the conversation up again once there is
 * money to read it with.
 */
class AnalyzeConversationInsight implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 300;

    /** Up to two hub calls (a retry on an unreadable answer) of 120 s each. */
    public int $timeout = 280;

    public function __construct(public int $conversationId) {}

    public function handle(ConversationAnalyzer $analyzer): void
    {
        $conversation = Conversation::find($this->conversationId);

        if ($conversation === null) {
            return;
        }

        // The observer and the sweep can both queue the same thread.
        $lock = Cache::lock("insights:conversation:{$this->conversationId}", 300);

        if (! $lock->get()) {
            return;
        }

        try {
            $analyzer->analyze($conversation);
        } catch (CreditExhaustedException) {
            Log::info('AnalyzeConversationInsight: balance empty, left for the sweep', [
                'conversation_id' => $this->conversationId,
            ]);
        } catch (InsightReadingException $e) {
            // "Not now" from the provider: back in the queue on its clock.
            // Anything else is final for this conversation as it is — the
            // second try of this job would pay for the same answer again.
            if ($e->kind === InsightReadingException::RETRY && $this->attempts() < $this->tries) {
                $this->release($e->retryAfter ?? 60);

                return;
            }

            Log::warning('AnalyzeConversationInsight: conversation not read', [
                'conversation_id' => $this->conversationId,
                'reason' => $e->reason,
                'error' => $e->getMessage(),
            ]);

            if ($e->kind !== InsightReadingException::CONTENT) {
                ConversationAnalyzer::markFailed($this->conversationId, $e->reason);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('AnalyzeConversationInsight: gave up on a conversation', [
            'conversation_id' => $this->conversationId,
            'error' => $e->getMessage(),
        ]);

        ConversationAnalyzer::markFailed($this->conversationId, $e->getMessage());
    }
}
