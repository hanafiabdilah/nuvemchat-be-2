<?php

namespace App\Services\Flow;

use App\Enums\Connection\Channel;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Crm\LeadStatus;
use App\Enums\Flow\FlowInvoiceStatus;
use App\Enums\Flow\FlowPaymentStatus;
use App\Enums\Flow\FlowStateStatus;
use App\Enums\Flow\NodeType;
use App\Enums\Integration\IntegrationCategory;
use App\Enums\Message\AttachmentStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Enums\Reservation\ReservationStatus;
use App\Events\ConversationHandoff;
use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Exceptions\Billing\CreditExhaustedException;
use App\Jobs\CheckFlowReceipt;
use App\Jobs\ExpireFlowPayment;
use App\Jobs\GenerateFlowMedia;
use App\Jobs\ReleaseFlowInvoice;
use App\Jobs\RunAiAgentTurn;
use App\Jobs\RunAiToolsPaymentBranch;
use App\Jobs\RunFlowCallNode;
use App\Jobs\RunFlowIntervalNode;
use App\Jobs\RunFlowMessageNode;
use App\Jobs\RunFlowReceiptTimeout;
use App\Jobs\RunFlowWaitResponseBuffer;
use App\Jobs\RunFlowWaitResponseTimeout;
use App\Jobs\RunReservationConfirmedBranch;
use App\Jobs\SendAiFollowUp;
use App\Jobs\SendAiHoldingMessage;
use App\Jobs\SendPixelEvent;
use App\Models\AiHubAgent;
use App\Models\AiHubProviderCredential;
use App\Models\AiHubRun;
use App\Models\AiMediaGeneration;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowEdge;
use App\Models\FlowInvoice;
use App\Models\FlowNode;
use App\Models\FlowPayment;
use App\Models\FlowReceipt;
use App\Models\FlowState;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Observers\ConversationObserver;
use App\Services\AiAgentHub\AiAgentHubTenantService;
use App\Services\AiAgentHub\AiAttachments;
use App\Services\AiAgentHub\AiConversationContext;
use App\Services\Incident\IncidentAiContext;
use App\Services\AiAgentHub\AiDeliveryPolicy;
use App\Services\AiAgentHub\AiFirstMessage;
use App\Services\AiAgentHub\AiFollowUp;
use App\Services\AiAgentHub\AiHoldingMessage;
use App\Services\AiAgentHub\AiMediaGenerator;
use App\Services\AiAgentHub\AiReceiptReader;
use App\Services\AiAgentHub\AiTranscription;
use App\Services\AiAgentHub\AiTranscripts;
use App\Services\AiAgentHub\AiTypingPresence;
use App\Services\AiAgentHub\AiVoiceReply;
use App\Services\AiAgentHub\Tools\AiToolCatalog;
use App\Services\AiAgentHub\Tools\AiToolHubSync;
use App\Services\Billing\SubscriptionGate;
use App\Services\BusinessHours;
use App\Services\HumanAvailabilityGate;
use App\Services\Catalog\OrderService;
use App\Services\Contact\ContactIdentity;
use App\Services\Contact\ContactTags;
use App\Services\Conversation\CallLog;
use App\Services\Conversation\SystemMessage;
use App\Services\Crm\CrmSubjects;
use App\Services\Crm\CrmTimeline;
use App\Services\Crm\LeadService;
use App\Services\Crm\TaskService;
use App\Services\Live\LiveActivity;
use App\Services\Media\MediaStorage;
use App\Services\Message\Apiway\ApiwaySendHttp;
use App\Services\Message\Apiway\ButtonReply;
use App\Services\Message\ApiwaySendQueue;
use App\Services\Message\InteractiveDelivery;
use App\Services\Message\MessageService;
use App\Services\Messaging\MessagingWindow;
use App\Services\Notification\WhatsappAlerts;
use App\Services\Reservations\ReservationAnnouncement;
use App\Services\Reservations\ReservationService;
use App\Services\Sales\SalesLedger;
use App\Support\Errors\TransportFailure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FlowExecutor
{
    /**
     * Safety-net cap on AI agent turns within a single AIAgent node before
     * forcing handoff. Prevents runaway loops if the hub's handoff signal
     * never fires.
     */
    protected const AI_MAX_TURNS = 20;

    /**
     * How many times one bubble of a Message node is sent before the sequence
     * gives up.
     *
     * Only failures that provably never reached the channel are retried (see
     * TransportFailure), so this cannot duplicate a bubble. Three attempts
     * across the backoff below spans about a minute of a channel being
     * unreachable, which is the shape of the outage this exists for: the one
     * that lost a greeting and an offer image on 27 Sep 2026 lasted ~40s.
     */
    protected const MESSAGE_MAX_ATTEMPTS = 3;

    /** Seconds to wait before the 2nd and 3rd attempt at the same bubble. */
    protected const MESSAGE_RETRY_BACKOFF = [5, 20];

    /**
     * Slack on top of a chain's own pauses before its claim on the node is
     * treated as abandoned. It is a floor under a chain whose worker died
     * mid-sequence: without it the node stays marked busy forever and never
     * sends again, which is the one failure a customer cannot recover from by
     * writing back.
     */
    protected const MESSAGE_CHAIN_GRACE = 300;

    /**
     * Most incoming messages folded into a single AI turn.
     *
     * A burst is the normal case, not the exception — turns wait out the
     * customer's typing (see scheduleAIAgentTurn) precisely so the several
     * messages one thought was split across arrive together. Past this many,
     * the newest survive: the tail of a long burst is what the answer is
     * actually about.
     */
    protected const AI_MAX_INPUT_MESSAGES = 10;

    /**
     * How long an AI turn will wait for an image that is still downloading
     * before answering without it.
     *
     * Media is fetched off the queue (DownloadInboundMedia), so at the moment
     * a webhook resumes the flow the file is almost never on disk yet —
     * without a pause the agent would answer every screenshot blind. The job
     * re-enters the turn the instant the bytes land, so in practice the wait
     * is a second or two; this ceiling only covers a download that died
     * without ever reaching its `failed()` handler.
     */
    protected const AI_MEDIA_WAIT_SECONDS = 300;

    /**
     * How long one conversation's AI turn holds the door shut behind it.
     *
     * Turns are queued, so two of them can reach a conversation at once — the
     * debounced burst and a message that landed while the hub was answering.
     * Generous on purpose: the lock expiring early is what would let the same
     * messages be answered twice, which is the bug this whole path exists to
     * prevent.
     */
    protected const AI_TURN_LOCK_SECONDS = 300;

    protected MessageService $messageService;

    protected AiAgentHubTenantService $aiAgentHubService;

    public function __construct()
    {
        $this->messageService = new MessageService;
        $this->aiAgentHubService = new AiAgentHubTenantService;
    }

    /**
     * Start a flow for a conversation
     */
    /**
     * Whether the flow this connection points at belongs to the same workspace.
     *
     * A cross-tenant `flow_id` is refused rather than repaired: the connection
     * is somebody's live inbox and quietly detaching its automation would be a
     * second outage on top of the first. It is logged loudly instead, because a
     * hit here means a row got written before the validation was scoped and
     * somebody has to look at it.
     */
    protected function flowBelongsToConnection(Connection $connection): bool
    {
        $flowTenantId = Flow::whereKey($connection->flow_id)->value('tenant_id');

        if ($flowTenantId !== null && (int) $flowTenantId === (int) $connection->tenant_id) {
            return true;
        }

        Log::error('FlowExecutor: refused a flow that belongs to another workspace', [
            'connection_id' => $connection->id,
            'connection_tenant_id' => $connection->tenant_id,
            'flow_id' => $connection->flow_id,
            'flow_tenant_id' => $flowTenantId,
        ]);

        return false;
    }

    public function startFlow(Conversation $conversation): void
    {
        // Automation flows are 1:1 only — never run in group conversations.
        if ($conversation->isGroup()) {
            return;
        }

        $connection = $conversation->connection;

        if (! $connection->flow_id) {
            return;
        }

        // ⚠️ Whose flow this is, checked at the point it runs rather than only
        // where it was chosen. Validation now scopes `flow_id` to the caller's
        // workspace, but rows written before that may already point elsewhere,
        // and a flow belonging to another tenant must not execute here whatever
        // put it there — it would read that workspace's script out to this
        // inbox and raise charges on their payment integration.
        if (! $this->flowBelongsToConnection($connection)) {
            return;
        }

        // Only start flow for Pending conversations (waiting for admin)
        if ($conversation->status !== ConversationStatus::Pending) {
            Log::info('FlowExecutor: Cannot start flow, conversation is not pending', [
                'conversation_id' => $conversation->id,
                'status' => $conversation->status->value,
            ]);

            return;
        }

        // Check if flow is already running
        $existingState = FlowState::where('conversation_id', $conversation->id)
            ->where('flow_id', $connection->flow_id)
            ->first();

        if ($existingState) {
            return; // Flow already running
        }

        // Find the Start node
        $startNode = FlowNode::where('flow_id', $connection->flow_id)
            ->where('type', NodeType::Start)
            ->first();

        if (! $startNode) {
            Log::warning('FlowExecutor: No start node found', [
                'flow_id' => $connection->flow_id,
            ]);

            return;
        }

        // Create flow state
        $flowState = FlowState::create([
            'conversation_id' => $conversation->id,
            'flow_id' => $connection->flow_id,
            'current_node_id' => $startNode->id,
            'state_data' => [],
            'status' => FlowStateStatus::Running,
        ]);

        // Execute from start node
        $this->executeFromNode($flowState, $startNode);
    }

    /**
     * Swap a node's texts for the customer's language, when its flow is set
     * to answer that way. No-op otherwise, and safe to call more than once.
     */
    protected function localize(FlowState $flowState, ?FlowNode $node): void
    {
        app(FlowLocalization::class)->localize($flowState, $node);
    }

    /**
     * Execute flow from a specific node
     */
    protected function executeFromNode(FlowState $flowState, FlowNode $node): void
    {
        // Check if conversation is still flow-eligible (Pending or AI-handling) before executing
        $conversation = $flowState->conversation->fresh();

        if (! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            Log::info('FlowExecutor: Flow stopped, conversation is no longer flow-eligible (flow state preserved)', [
                'conversation_id' => $conversation->id,
                'status' => $conversation->status->value,
                'flow_state_id' => $flowState->id,
            ]);

            // Don't delete flow state - preserve context data
            return;
        }

        Log::info('FlowExecutor: Executing node', [
            'node_id' => $node->id,
            'node_type' => $node->type->value,
        ]);

        // A flow set to answer in the customer's language speaks this node's
        // texts in it. Every node passes through here, so this one call covers
        // the first run of every type; the paths that come back to a parked
        // node later (a timer, a job, the next message) call it themselves.
        $this->localize($flowState, $node);

        // Every node passes through here, so one emit covers every type.
        // Most of them finish in under a millisecond and are superseded almost
        // immediately — the panel's status line barely shows them. They are
        // broadcast anyway because the client keeps a trail of the last few,
        // and a Condition that silently took the wrong branch is exactly the
        // thing that trail exists to make visible.
        LiveActivity::flowNode($conversation, $node);

        // Handle different node types
        switch ($node->type) {
            case NodeType::Start:
                // Start node just moves to the next node
                $this->moveToNextNode($flowState, $node);
                break;

            case NodeType::Message:
                $this->executeMessageNode($flowState, $node);
                break;

            case NodeType::Interval:
                $this->executeIntervalNode($flowState, $node);
                break;

            case NodeType::Call:
                $this->executeCallNode($flowState, $node);
                break;

            case NodeType::Response:
                $this->executeResponseNode($flowState, $node);
                break;

            case NodeType::WaitResponse:
                $this->executeWaitResponseNode($flowState, $node);
                break;

            case NodeType::Condition:
                $this->executeConditionNode($flowState, $node);
                break;

            case NodeType::Tagging:
                $this->executeTaggingNode($flowState, $node);
                break;

                // One machinery for both: the AI-with-actions node is an AI Agent
                // node that may also act, and everything keyed to the node id —
                // turns, burst window, welcome, handoff — works for either.
            case NodeType::AIAgent:
            case NodeType::AiTools:
                $this->executeAIAgentNode($flowState, $node);
                break;

            case NodeType::HttpRequest:
                $this->executeHttpNode($flowState, $node);
                break;

            case NodeType::Interactive:
                $this->executeInteractiveNode($flowState, $node);
                break;

            case NodeType::Status:
                $this->executeStatusNode($flowState, $node);
                break;

            case NodeType::Action:
                $this->executeActionNode($flowState, $node);
                break;

            case NodeType::Payment:
                $this->executePaymentNode($flowState, $node);
                break;

            case NodeType::PixKey:
                $this->executePixKeyNode($flowState, $node);
                break;

            case NodeType::Invoice:
                $this->executeInvoiceNode($flowState, $node);
                break;

            case NodeType::Pixel:
                $this->executePixelNode($flowState, $node);
                break;

            case NodeType::Receipt:
                $this->executeReceiptNode($flowState, $node);
                break;

            case NodeType::AiMedia:
                $this->executeAiMediaNode($flowState, $node);
                break;

            case NodeType::GoToFlow:
                $this->executeGoToFlowNode($flowState, $node);
                break;

            case NodeType::SplitTest:
                $this->executeSplitTestNode($flowState, $node);
                break;

            case NodeType::PhoneRouter:
                $this->executePhoneRouterNode($flowState, $node);
                break;

            default:
                Log::warning('FlowExecutor: Unsupported node type', [
                    'node_type' => $node->type->value,
                ]);
                break;
        }
    }

    /**
     * Execute a Message node — send its bubbles, in order, then move on.
     *
     * A node holds a list now (see MessageNodes), and every bubble may carry a
     * pause before it. With no pauses anywhere the whole thing runs inline, the
     * way a single message always did. With one, the sequence moves to the
     * queue: the pause used to be a sleep() inside the webhook request that
     * delivered the customer's message, and a webhook that sleeps is a webhook
     * the channel retries.
     */
    protected function executeMessageNode(FlowState $flowState, FlowNode $node): void
    {
        $conversation = $flowState->conversation;
        $items = MessageNodes::items($node->data ?? []);

        if ($items === []) {
            // Nothing authored yet — the same treatment an unconfigured
            // interactive or action node gets: step over it rather than stall.
            Log::info('FlowExecutor: Message node has nothing to send, skipping', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
            ]);

            $this->finishMessageNode($flowState, $node);

            return;
        }

        try {
            if ($this->messageChainInFlight($flowState, $node)) {
                // A queued sequence already owns this node. It will finish and
                // move the flow on; re-entering here would send it all again.
                Log::info('FlowExecutor: Message sequence already running, skipping', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                ]);

                return;
            }

            if (! MessageNodes::hasDelay($items)) {
                foreach ($items as $index => $item) {
                    $delivery = $this->sendMessageItem($flowState, $node, $item, $index);

                    if ($delivery->sent) {
                        continue;
                    }

                    if ($delivery->retriable) {
                        // Waiting here is not an option: this runs inside the
                        // webhook that delivered the customer's message, and a
                        // webhook that sleeps is a webhook the channel retries.
                        // So the rest of the sequence — starting with the bubble
                        // that just failed — is handed to the chain, which is
                        // already built to pause between bubbles.
                        $this->startMessageChain(
                            $flowState,
                            $node,
                            $items,
                            $index,
                            self::MESSAGE_RETRY_BACKOFF[0],
                            1,
                        );

                        return;
                    }

                    $this->failMessageNode($flowState, $node, $index, $delivery);

                    return;
                }

                $this->finishMessageNode($flowState, $node);

                return;
            }

            $this->startMessageChain($flowState, $node, $items);
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing message node', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Send one bubble of a Message node and say what happened to it.
     *
     * ⚠️ This used to log a failure and return, and the caller walked on to the
     * next bubble. That is what produced the failure this method was rewritten
     * for: on 27 Sep 2026 a WhatsApp instance was unreachable for ~40s, a
     * greeting and the offer image were dropped, no row was ever written for
     * either — so nothing in the dashboard showed it — and the customer got the
     * third bubble first. From their seat the sequence had arrived scrambled,
     * and the funnel went on to ask "posso enviar?" about material that never
     * left the building.
     *
     * @param  array<string, mixed>  $item
     */
    protected function sendMessageItem(FlowState $flowState, FlowNode $node, array $item, int $index): BubbleDelivery
    {
        $conversation = $flowState->conversation;

        try {
            $message = $this->sendByMessageType($conversation, $item, $flowState);

            if (! $message) {
                // A handler that answers null rather than throwing: it decided
                // there was nothing to send. Not worth another attempt.
                Log::error('FlowExecutor: Failed to send message', [
                    'node_id' => $node->id,
                    'index' => $index,
                    'conversation_id' => $conversation->id,
                ]);

                return BubbleDelivery::failed(null);
            }

            $unconfirmed = ApiwaySendQueue::isUnconfirmed($message->meta);

            Log::info($unconfirmed ? 'FlowExecutor: Message not confirmed by the channel' : 'FlowExecutor: Message sent', [
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'node_id' => $node->id,
                'index' => $index,
            ]);

            broadcast(new MessageReceived($message));

            return $unconfirmed ? BubbleDelivery::unconfirmed() : BubbleDelivery::sent();
        } catch (\Throwable $th) {
            $retriable = TransportFailure::undelivered($th);

            Log::error('FlowExecutor: Error sending message node bubble', [
                'node_id' => $node->id,
                'index' => $index,
                'conversation_id' => $conversation->id,
                'retriable' => $retriable,
                'error' => $th->getMessage(),
            ]);

            return $retriable
                ? BubbleDelivery::retriable($th->getMessage())
                : BubbleDelivery::failed($th->getMessage());
        }
    }

    /**
     * Every bubble is out — hand the flow to whatever comes next.
     *
     * A Message node never waits: pausing for the customer is the Wait for
     * reply node's job. With nothing wired after it the flow is finished here,
     * and marked so — left running on this node, the customer's next message
     * would send the whole sequence again.
     */
    protected function finishMessageNode(FlowState $flowState, FlowNode $node): void
    {
        if (! $node->outgoingEdges()->exists()) {
            Log::info('FlowExecutor: Flow completed after its last message', [
                'flow_state_id' => $flowState->id,
                'node_id' => $node->id,
            ]);

            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->moveToNextNode($flowState, $node);
    }

    /**
     * Hand a sequence to the queue, starting at one bubble.
     *
     * Normally that is the first one, and the pause is its own. The other caller
     * is the inline path recovering from an unreachable channel: it starts part
     * way in, on the bubble that just failed, with a retry backoff instead.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  int  $index  First bubble this chain is responsible for.
     * @param  int|null  $delay  Pause before it; its own when null.
     * @param  int  $attempt  Sends of that bubble already failed.
     */
    protected function startMessageChain(
        FlowState $flowState,
        FlowNode $node,
        array $items,
        int $index = 0,
        ?int $delay = null,
        int $attempt = 0,
    ): void {
        $token = (string) Str::uuid();
        $delay ??= (int) ($items[$index]['delay'] ?? 0);
        $stateData = $flowState->state_data ?? [];

        $stateData[$this->messageChainKey($node->id)] = [
            'token' => $token,
            // Which bubble is next. Nothing reads it while the chain runs — the
            // job carries its own index — but a paused flow needs it to pick
            // the sequence up where it stopped instead of from the top.
            'index' => $index,
            'expires_at' => $this->messageChainExpiry($items, $index, $delay),
        ];

        $flowState->update(['state_data' => $stateData]);

        RunFlowMessageNode::dispatch($flowState->id, $node->id, $index, $token, $attempt)
            ->delay(now()->addSeconds($delay));

        // Only for a pause the author asked for. $attempt > 0 means this is a
        // retry backoff after an unreachable channel — telling the customer we
        // are typing while we are in fact failing to reach WhatsApp is the one
        // thing worse than the silence.
        if ($attempt === 0) {
            $this->fillPause($flowState, $node, $items, $index, $token, $delay);
        }

        LiveActivity::flowDelay($flowState->conversation, $node, $delay, $index, count($items));

        Log::info('FlowExecutor: Message sequence queued', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'items' => count($items),
            'from_index' => $index,
            'attempt' => $attempt,
        ]);
    }

    /**
     * When this chain's claim on the node stops being believed.
     *
     * Measured from the work still ahead of it rather than from the whole node,
     * so a chain that starts part way in — or is waiting out a retry backoff —
     * does not claim a longer window than it needs. A chain that died is then
     * forgotten sooner, and the node can send again.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  int  $index  Bubble about to run.
     * @param  int  $waitBefore  Seconds until it does — its own pause, or a
     *                           retry backoff, which is not the same number.
     */
    protected function messageChainExpiry(array $items, int $index, int $waitBefore): int
    {
        $remaining = $waitBefore;

        // From the *next* bubble on: the wait before this one is $waitBefore,
        // and counting its own pause as well would charge it twice.
        for ($i = $index + 1; $i < count($items); $i++) {
            $remaining += (int) ($items[$i]['delay'] ?? 0);
        }

        return now()->addSeconds($remaining + self::MESSAGE_CHAIN_GRACE)->timestamp;
    }

    /**
     * Send the same bubble again, after a pause.
     *
     * Deliberately a fresh delayed job rather than a sleep inside this one: the
     * `default` worker this runs on is shared with every other tenant's bubbles,
     * and holding it through a backoff plus another connect timeout is how one
     * unreachable instance becomes everybody's delay. The chain token is kept,
     * so ownership of the node does not change hands.
     *
     * The expiry is pushed out to cover the wait. Without that the chain can
     * outlive its own claim while it is still working, and the next job steps
     * aside as a stale one — the sequence would stop silently, which is the
     * failure this whole path exists to end.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function retryMessageItem(
        FlowState $flowState,
        FlowNode $node,
        array $items,
        int $index,
        string $token,
        int $attempt,
    ): void {
        $backoff = self::MESSAGE_RETRY_BACKOFF[$attempt - 1]
            ?? self::MESSAGE_RETRY_BACKOFF[count(self::MESSAGE_RETRY_BACKOFF) - 1];

        $stateData = $flowState->state_data ?? [];
        $stateData[$this->messageChainKey($node->id)] = [
            'token' => $token,
            'expires_at' => $this->messageChainExpiry($items, $index, $backoff),
        ];

        $flowState->update(['state_data' => $stateData]);

        RunFlowMessageNode::dispatch($flowState->id, $node->id, $index, $token, $attempt)
            ->delay(now()->addSeconds($backoff));

        LiveActivity::flowDelay($flowState->conversation, $node, $backoff, $index, count($items));

        Log::warning('FlowExecutor: retrying a message node bubble the channel never received', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'index' => $index,
            'attempt' => $attempt,
            'backoff_seconds' => $backoff,
        ]);
    }

    /**
     * A bubble could not be delivered — stop here and say so.
     *
     * Walking on was the old behaviour and it is the wrong one: the rest of a
     * sequence is written on the assumption that what came before it arrived,
     * so continuing sends a script that talks about material the customer never
     * received. Stopping leaves the conversation Pending, which is the queue
     * everybody watches, and the note is what tells the agent who picks it up
     * why the thread ends mid-sentence.
     *
     * Failed rather than Stopped: Stopped means a human took the conversation
     * off the bot, and these two should not read the same in the Live board.
     */
    protected function failMessageNode(FlowState $flowState, FlowNode $node, int $index, BubbleDelivery $delivery): void
    {
        $position = $index + 1;
        $reason = $delivery->reason;

        // The bubble this indicator was promising is never arriving.
        FlowPresence::stop($flowState->conversation);

        Log::error('FlowExecutor: message sequence stopped, a bubble could not be delivered', [
            'flow_state_id' => $flowState->id,
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'index' => $index,
            'reason' => $reason,
            'unconfirmed' => $delivery->unconfirmed,
        ]);

        // `reason` is already our own copy — MessageService::guard() translated
        // whatever the channel said before it ever got here — so it is safe to
        // put in front of an agent.
        SystemMessage::info(
            $flowState->conversation,
            match (true) {
                $delivery->unconfirmed => "The flow stopped: WhatsApp did not confirm message {$position}. It may have reached the customer, so check before sending it again.",
                filled($reason) => "The flow stopped: message {$position} could not be delivered. {$reason}",
                default => "The flow stopped: message {$position} could not be delivered.",
            },
            match (true) {
                $delivery->unconfirmed => 'flow_message_unconfirmed',
                filled($reason) => 'flow_message_failed_reason',
                default => 'flow_message_failed',
            },
            array_filter(['position' => $position, 'reason' => $reason]),
        );

        WhatsappAlerts::flowFailed($flowState->conversation, $flowState->flow?->name, $reason);

        $this->endFlowHere($flowState, FlowStateStatus::Failed);
    }

    /**
     * Send one queued bubble and either queue the next or move the flow on.
     *
     * Called by RunFlowMessageNode. Every early return is a chain that no
     * longer owns the node: a newer one took over, an agent took the
     * conversation, or the flow left this node by some other path.
     */
    public function runScheduledMessageItem(int $flowStateId, int $nodeId, int $index, string $token, int $attempt = 0): void
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || $this->messageChainToken($flowState, $nodeId) !== $token) {
            return;
        }

        $node = FlowNode::find($nodeId);
        $conversation = $flowState->conversation;
        $this->localize($flowState, $node);

        $stillOurs = $flowState->status === FlowStateStatus::Running
            && $flowState->current_node_id === $nodeId
            && $node
            && $node->type === NodeType::Message
            && $conversation
            && in_array($conversation->status, ConversationStatus::flowEligible(), true);

        if (! $stillOurs) {
            // Ours to clear: nobody else holds this token, and leaving it set
            // would block the node if the flow ever came back round to it.
            $this->clearMessageChain($flowState, $nodeId);

            // No message is coming to clear the indicator, and on API Way
            // nothing expires it either — so this call is the difference
            // between a stopped sequence and a bot that types forever.
            FlowPresence::stop($conversation);

            return;
        }

        $items = MessageNodes::items($node->data ?? []);
        $item = $items[$index] ?? null;

        if ($item === null) {
            $this->clearMessageChain($flowState, $nodeId);
            $this->finishMessageNode($flowState, $node);

            return;
        }

        $delivery = $this->sendMessageItem($flowState, $node, $item, $index);

        if (! $delivery->sent) {
            if ($delivery->retriable && $attempt + 1 < self::MESSAGE_MAX_ATTEMPTS) {
                $this->retryMessageItem($flowState, $node, $items, $index, $token, $attempt + 1);

                return;
            }

            $this->clearMessageChain($flowState, $nodeId);
            $this->failMessageNode($flowState, $node, $index, $delivery);

            return;
        }

        $next = $items[$index + 1] ?? null;

        if ($next === null) {
            $this->clearMessageChain($flowState, $nodeId);
            $this->finishMessageNode($flowState, $node);

            return;
        }

        $nextDelay = (int) ($next['delay'] ?? 0);

        // Kept in step with the job, so a flow paused during this wait knows
        // which bubble it still owes.
        $stateData = $flowState->state_data ?? [];

        if (is_array($stateData[$this->messageChainKey($nodeId)] ?? null)) {
            $stateData[$this->messageChainKey($nodeId)]['index'] = $index + 1;
            $flowState->update(['state_data' => $stateData]);
        }

        RunFlowMessageNode::dispatch($flowStateId, $nodeId, $index + 1, $token)
            ->delay(now()->addSeconds($nextDelay));

        $this->fillPause($flowState, $node, $items, $index + 1, $token, $nextDelay);

        LiveActivity::flowDelay($conversation, $node, $nextDelay, $index + 1, count($items));
    }

    /**
     * Show the customer that the next bubble is being prepared, for as long as
     * the flow is pausing before it.
     *
     * The pause is why this exists at all: a Message node's delay is written to
     * make a sequence read like somebody typing, and until now it read like a
     * number that had stopped answering. The kind follows the bubble — an audio
     * bubble is a voice note being recorded, and WhatsApp draws that
     * differently from typing, which is exactly the point.
     *
     * Wrapped, because a pause must happen whether or not it can be dressed up.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function fillPause(
        FlowState $flowState,
        FlowNode $node,
        array $items,
        int $index,
        string $token,
        int $delay,
    ): void {
        $item = $items[$index] ?? null;

        if ($delay <= 0 || $item === null || ! MessageNodes::presenceEnabled($item)) {
            return;
        }

        try {
            FlowPresence::start(
                $flowState,
                $this->messageChainKey($node->id),
                $token,
                $delay,
                MessageNodes::presenceKind($item),
            );
        } catch (\Throwable $th) {
            FlowPresence::reportFailure($th, $flowState->id, $this->messageChainKey($node->id));
        }
    }

    protected function messageChainKey(int $nodeId): string
    {
        return "_message_chain_{$nodeId}";
    }

    /**
     * The token of the sequence currently owning this node, if any is still
     * within its expiry.
     */
    protected function messageChainToken(FlowState $flowState, int $nodeId): ?string
    {
        $chain = $flowState->state_data[$this->messageChainKey($nodeId)] ?? null;

        if (! is_array($chain)) {
            return null;
        }

        if ((int) ($chain['expires_at'] ?? 0) < now()->timestamp) {
            return null;
        }

        $token = $chain['token'] ?? null;

        return is_string($token) ? $token : null;
    }

    protected function messageChainInFlight(FlowState $flowState, FlowNode $node): bool
    {
        return $this->messageChainToken($flowState, $node->id) !== null;
    }

    protected function clearMessageChain(FlowState $flowState, int $nodeId): void
    {
        $stateData = $flowState->state_data ?? [];

        if (! array_key_exists($this->messageChainKey($nodeId), $stateData)) {
            return;
        }

        unset($stateData[$this->messageChainKey($nodeId)]);
        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * Execute an Interval node — hold the flow for a while, then carry on.
     *
     * The pause a Message node's delay could never be: that one is attached to
     * a bubble and only ever paces a sequence, so a wait *between* two nodes
     * had to be faked with an empty Message node — which does not work, because
     * a bubble with nothing in it is skipped at send time.
     *
     * Parked on the queue rather than slept through, for the reason every pause
     * in this class is: this can run inside the webhook that delivered the
     * customer's message, and a webhook that sleeps is a webhook the channel
     * retries.
     */
    protected function executeIntervalNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $seconds = IntervalNodes::seconds($data);
        $conversation = $flowState->conversation;

        if ($seconds <= 0) {
            // A node that waits for nothing. Stepping over it beats queueing a
            // job that would come straight back — and an author who has not
            // filled the field in yet should not have their flow stall on it.
            $this->moveToNextNode($flowState, $node);

            return;
        }

        if ($this->intervalToken($flowState, $node->id) !== null) {
            // Already counting down. Re-arming would restart the wait, so a
            // second pass through here would keep pushing the end away.
            Log::info('FlowExecutor: Interval already running, leaving it alone', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
            ]);

            return;
        }

        $token = (string) Str::uuid();
        $stateData = $flowState->state_data ?? [];

        $stateData[IntervalNodes::claimKey($node->id)] = [
            'token' => $token,
            'resume_at' => now()->addSeconds($seconds)->timestamp,
            // Outlives the wait by a margin, so a job that never ran eventually
            // stops blocking a node the flow may come back round to.
            'expires_at' => now()->addSeconds($seconds + IntervalNodes::CLAIM_GRACE_SECONDS)->timestamp,
        ];

        $flowState->update(['state_data' => $stateData]);

        RunFlowIntervalNode::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addSeconds($seconds));

        if (IntervalNodes::presenceEnabled($data)) {
            try {
                FlowPresence::start($flowState, IntervalNodes::claimKey($node->id), $token, $seconds);
            } catch (\Throwable $th) {
                FlowPresence::reportFailure($th, $flowState->id, IntervalNodes::claimKey($node->id));
            }
        }

        LiveActivity::flowInterval($conversation, $node, $seconds);

        Log::info('FlowExecutor: Interval started', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'seconds' => $seconds,
        ]);
    }

    /**
     * The interval elapsed — move the flow on.
     *
     * Called by RunFlowIntervalNode, and the only thing that ends this wait: a
     * customer who writes during it is answered by nobody and moves nothing,
     * which is the whole difference between this node and Wait for reply.
     *
     * Every early return is a wait that is no longer anybody's: a newer run
     * took the node, a person took the conversation, or the flow left by some
     * other path.
     */
    public function runIntervalElapsed(int $flowStateId, int $nodeId, string $token): void
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || $this->intervalToken($flowState, $nodeId) !== $token) {
            return;
        }

        $node = FlowNode::find($nodeId);
        $conversation = $flowState->conversation;

        $stillOurs = $flowState->status === FlowStateStatus::Running
            && $flowState->current_node_id === $nodeId
            && $node
            && $node->type === NodeType::Interval
            && $conversation
            && in_array($conversation->status, ConversationStatus::flowEligible(), true);

        // Ours to clear either way: nobody else holds this token, and leaving
        // it set would block the node if the flow came back round to it.
        $this->clearIntervalClaim($flowState, $nodeId);

        if (! $stillOurs) {
            // No message is coming to clear an indicator this node may have
            // lit, and on API Way nothing expires it either.
            FlowPresence::stop($conversation);

            return;
        }

        if (! $node->outgoingEdges()->exists()) {
            Log::info('FlowExecutor: Flow completed after its last interval', [
                'flow_state_id' => $flowState->id,
                'node_id' => $node->id,
            ]);

            FlowPresence::stop($conversation);
            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->moveToNextNode($flowState, $node);
    }

    /**
     * The token of the run currently waiting on this node, if it is still
     * within its expiry.
     */
    protected function intervalToken(FlowState $flowState, int $nodeId): ?string
    {
        $claim = ($flowState->state_data ?? [])[IntervalNodes::claimKey($nodeId)] ?? null;

        if (! is_array($claim)) {
            return null;
        }

        if ((int) ($claim['expires_at'] ?? 0) < now()->timestamp) {
            return null;
        }

        $token = $claim['token'] ?? null;

        return is_string($token) ? $token : null;
    }

    protected function clearIntervalClaim(FlowState $flowState, int $nodeId): void
    {
        $stateData = $flowState->state_data ?? [];

        if (! array_key_exists(IntervalNodes::claimKey($nodeId), $stateData)) {
            return;
        }

        unset($stateData[IntervalNodes::claimKey($nodeId)]);
        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * Execute a Call node — ring the customer, wait for the call to end, carry on.
     *
     * The API Way core places the call and answers straight away with its id
     * and how long it can last; the flow parks here, like an interval, until
     * the core reports the end (CallResult, or whatsmeow's own terminate) —
     * or, failing that, until the longest the call could have run.
     *
     * Never stalls a funnel: a channel that cannot call, or a core that
     * refuses, steps over the node with {{call_status}} saying why. The call
     * is a nudge before the next message, not a gate in front of it.
     */
    protected function executeCallNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;

        if ($this->callToken($flowState, $node->id) !== null) {
            // Already ringing. Running the node again would ring the customer
            // a second time.
            Log::info('FlowExecutor: Call already in progress, leaving it alone', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
            ]);

            return;
        }

        if (! $conversation->connection?->channel->supportsCalls()) {
            Log::info('FlowExecutor: Call node skipped, this connection cannot place calls', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'channel' => $conversation->connection?->channel->value,
            ]);

            $this->setCallStatus($flowState, CallNodes::STATUS_UNAVAILABLE);
            $this->finishCallNode($flowState, $node);

            return;
        }

        $ringSeconds = CallNodes::ringSeconds($data);
        $audioUrl = CallNodes::audioUrl($data);
        $audioUrl = $audioUrl !== null ? trim($this->interpolateVariables($audioUrl, $flowState)) : null;
        $audioUrl = $audioUrl === '' ? null : $audioUrl;

        try {
            $placed = (new MessageService)->placeCall($conversation, $ringSeconds, $audioUrl);
        } catch (\Throwable $th) {
            // Already our own copy: MessageService::guard() translated
            // whatever the core said before it got here.
            $reason = trim($th->getMessage());

            Log::warning('FlowExecutor: Call node could not place the call', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'reason' => $reason,
            ]);

            SystemMessage::info(
                $conversation,
                $reason !== '' ? "The flow could not call the customer. {$reason}" : 'The flow could not call the customer.',
                $reason !== '' ? 'flow_call_failed_reason' : 'flow_call_failed',
                array_filter(['reason' => $reason]),
            );

            $this->setCallStatus($flowState, CallNodes::STATUS_FAILED);
            $this->finishCallNode($flowState, $node);

            return;
        }

        CallLog::outgoing($conversation, $placed['call_id'], array_filter([
            'ring_seconds' => $ringSeconds,
            'audio' => $placed['audio'] ?: null,
        ]));

        $wait = CallNodes::waitSeconds($ringSeconds, $placed['max_seconds'], $placed['audio']);
        $token = (string) Str::uuid();
        $stateData = $flowState->state_data ?? [];

        $stateData[CallNodes::VARIABLE] = CallNodes::STATUS_RINGING;
        $stateData[CallNodes::claimKey($node->id)] = [
            'token' => $token,
            'call_id' => $placed['call_id'],
            'resume_at' => now()->addSeconds($wait)->timestamp,
            'expires_at' => now()->addSeconds($wait + CallNodes::CLAIM_GRACE_SECONDS)->timestamp,
        ];

        $flowState->update(['state_data' => $stateData]);

        RunFlowCallNode::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addSeconds($wait));

        LiveActivity::flowCall($conversation, $node, $wait);

        Log::info('FlowExecutor: Call placed', [
            'node_id' => $node->id,
            'conversation_id' => $conversation->id,
            'call_id' => $placed['call_id'],
            'ring_seconds' => $ringSeconds,
            'audio' => $placed['audio'],
            'wait_seconds' => $wait,
        ]);
    }

    /**
     * The call the flow is waiting on ended — the API Way webhook says so.
     *
     * Moves the flow on now rather than when the timer fires, and with the
     * real outcome in {{call_status}}. A call nobody is waiting on any more
     * (the timer won, a person took the conversation) only has its note
     * updated, which the webhook already did.
     */
    public function callEnded(Conversation $conversation, string $callId, string $status): void
    {
        $flowState = FlowState::where('conversation_id', $conversation->id)->first();
        $nodeId = (int) ($flowState?->current_node_id ?? 0);

        if (! $flowState || $nodeId === 0) {
            return;
        }

        $claim = ($flowState->state_data ?? [])[CallNodes::claimKey($nodeId)] ?? null;

        if (! is_array($claim) || ($claim['call_id'] ?? null) !== $callId || ! is_string($claim['token'] ?? null)) {
            return;
        }

        $this->runCallFinished($flowState->id, $nodeId, $claim['token'], $status);
    }

    /**
     * The flow's wait on a call is over: the call ended (with $status), or the
     * timer ran out (no status).
     *
     * Two paths reach this for the same call — the webhook and the timer — so
     * the claim is taken under a lock and only the first moves the flow; the
     * other finds the token gone. The move itself happens outside the lock,
     * since the next node may take a while.
     */
    public function runCallFinished(int $flowStateId, int $nodeId, string $token, ?string $status = null): void
    {
        try {
            $advance = Cache::lock("flow-call:{$flowStateId}:{$nodeId}", 30)->block(10, function () use ($flowStateId, $nodeId, $token, $status) {
                $flowState = FlowState::find($flowStateId);

                if (! $flowState || $this->callToken($flowState, $nodeId) !== $token) {
                    return null;
                }

                $node = FlowNode::find($nodeId);
                $conversation = $flowState->conversation;
                $stateData = $flowState->state_data ?? [];

                unset($stateData[CallNodes::claimKey($nodeId)]);

                // Recorded even when the flow is no longer here to read it: the
                // variable is the conversation's record of how the call went.
                $stateData[CallNodes::VARIABLE] = $status
                    ?? (($stateData[CallNodes::VARIABLE] ?? null) === CallNodes::STATUS_RINGING
                        ? CallNodes::STATUS_UNKNOWN
                        : ($stateData[CallNodes::VARIABLE] ?? CallNodes::STATUS_UNKNOWN));

                $flowState->update(['state_data' => $stateData]);

                $stillOurs = $flowState->status === FlowStateStatus::Running
                    && $flowState->current_node_id === $nodeId
                    && $node
                    && $node->type === NodeType::Call
                    && $conversation
                    && in_array($conversation->status, ConversationStatus::flowEligible(), true);

                return $stillOurs ? [$flowState, $node] : null;
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // The other path holds it, and it is the one moving the flow.
            Log::info('FlowExecutor: Call end already being handled', [
                'flow_state_id' => $flowStateId,
                'node_id' => $nodeId,
            ]);

            return;
        }

        if ($advance === null) {
            return;
        }

        [$flowState, $node] = $advance;

        $this->finishCallNode($flowState, $node);
    }

    /** Leave the Call node: on to the next one, or the end of the flow. */
    protected function finishCallNode(FlowState $flowState, FlowNode $node): void
    {
        if (! $node->outgoingEdges()->exists()) {
            Log::info('FlowExecutor: Flow completed after its last call', [
                'flow_state_id' => $flowState->id,
                'node_id' => $node->id,
            ]);

            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->moveToNextNode($flowState, $node);
    }

    protected function setCallStatus(FlowState $flowState, string $status): void
    {
        $stateData = $flowState->state_data ?? [];
        $stateData[CallNodes::VARIABLE] = $status;
        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * The token of the run currently waiting on this node's call, if it is
     * still within its expiry.
     */
    protected function callToken(FlowState $flowState, int $nodeId): ?string
    {
        $claim = ($flowState->state_data ?? [])[CallNodes::claimKey($nodeId)] ?? null;

        if (! is_array($claim) || (int) ($claim['expires_at'] ?? 0) < now()->timestamp) {
            return null;
        }

        $token = $claim['token'] ?? null;

        return is_string($token) ? $token : null;
    }

    /**
     * Execute a Response node - sends a prompt and WAITS for user input
     * Note: Does NOT move to next node - waits for resumeFlow() with user input
     */
    protected function executeResponseNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data;
        $conversation = $flowState->conversation;

        try {
            // Dispatch send by message_type (text / image / audio / video / document)
            $message = $this->sendByMessageType($conversation, $data, $flowState);

            if ($message) {
                Log::info('FlowExecutor: Response prompt sent, waiting for user input', [
                    'message_id' => $message->id,
                    'conversation_id' => $conversation->id,
                    'node_id' => $node->id,
                    'variable_key' => $data['variable_key'] ?? null,
                ]);

                broadcast(new MessageReceived($message));

                // Set flag to indicate prompt has been sent
                $stateData = $flowState->state_data ?? [];
                $stateData["_response_sent_{$node->id}"] = true;
                $flowState->update(['state_data' => $stateData]);

                // The one phase that can last an afternoon, so it is also the
                // one worth naming precisely: the panel shows which variable
                // the flow is holding out for. No deadline — a limit belongs
                // to the Wait for reply node.
                LiveActivity::flowAwaiting(
                    $conversation,
                    $node,
                    0,
                    ['variable_key' => $data['variable_key'] ?? null],
                );

                // DON'T move to next node - stay on this Response node
                // Wait for user to reply, which will be handled in resumeFlow()
            } else {
                Log::error('FlowExecutor: Failed to send response prompt', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                ]);
            }
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing response node', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Execute an Interactive node — send WhatsApp reply buttons, a list menu or
     * a media carousel and WAIT, exactly like a Response node. Each option is
     * its own outgoing branch, so the customer's pick decides which edge the
     * flow takes; that happens in handleInteractiveNodeInput() once the reply
     * arrives.
     *
     * A link-out carousel is the one shape with nothing to wait for: its cards
     * open a browser rather than reply, so the flow sends and carries on.
     */
    protected function executeInteractiveNode(FlowState $flowState, FlowNode $node): void
    {
        $conversation = $flowState->conversation;
        $data = $this->interpolateInteractiveData($node->data ?? [], $flowState);
        $options = InteractiveNodes::options($data);

        if (! InteractiveNodes::isSendable($data)) {
            Log::warning('FlowExecutor: Interactive node is incomplete, skipping', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'interactive_type' => InteractiveNodes::type($data),
            ]);

            // Nothing to ask, so nothing to branch on: fall through the first
            // edge rather than stranding the conversation on a silent node.
            $this->moveToNextNode($flowState, $node);

            return;
        }

        try {
            $native = $conversation->connection->channel->supportsInteractiveType(InteractiveNodes::type($data));
            $message = null;

            if ($native) {
                try {
                    $message = $this->messageService->sendInteractive($conversation, InteractiveNodes::sendPayload($data));
                } catch (\Throwable $th) {
                    // The Cloud API refusing is a real failure and stays one.
                    // Elsewhere the buttons are a nicer drawing of a menu this
                    // node can also spell out — but only when nothing can have
                    // gone out, or the customer gets the question twice.
                    if ($conversation->connection->channel->supportsInteractiveMessages() || ! InteractiveDelivery::canFallBack($th)) {
                        throw $th;
                    }

                    Log::warning('FlowExecutor: buttons refused, sending the numbered menu instead', [
                        'node_id' => $node->id,
                        'conversation_id' => $conversation->id,
                        'error' => $th->getMessage(),
                    ]);

                    $native = false;
                }
            }

            if (! $native) {
                $message = $this->sendInteractiveAsPlainText($flowState, $conversation, $data);
            }

            if (! $message) {
                Log::error('FlowExecutor: Failed to send interactive message', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                ]);

                return;
            }

            if ($native) {
                $message->update(['sent_by_flow_id' => $flowState->flow_id]);
                broadcast(new MessageReceived($message));
            }

            Log::info('FlowExecutor: Interactive message sent', [
                'node_id' => $node->id,
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'options' => count($options),
                'as_plain_text' => ! $native,
            ]);

            if (! InteractiveNodes::awaitsReply($data)) {
                $this->moveToNextNode($flowState, $node);

                return;
            }

            // Mark the prompt as sent and stay put — the next inbound message
            // is the answer, routed back here through resumeFlow(). The wrong
            // answer tally starts over: a customer who comes back to this menu
            // is not carrying the mistakes from the last time they saw it.
            $stateData = $flowState->state_data ?? [];
            $stateData["_interactive_sent_{$node->id}"] = true;
            unset($stateData[InteractiveNodes::attemptsKey($node->id)]);
            $flowState->update(['state_data' => $stateData]);

            // No timeout branch exists on this node, so there is no clock to
            // show — only that the flow is holding for a tap, and on how many
            // options.
            LiveActivity::flowAwaiting($conversation, $node, null, [
                'options' => count($options),
            ]);
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing interactive node', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Route the customer's selection to the matching branch.
     *
     * The tap arrives as an inbound `interactive` message whose reply id is the
     * option id we sent; typed answers are matched by title or by position.
     *
     * An answer that matches nothing used to leave the flow sitting here in
     * complete silence. Behind buttons that was fine — the menu is still on
     * screen and the customer taps again. On a channel where the menu is text,
     * it is a dead end: somebody writes "oi" and the bot never speaks again. So
     * a miss now answers (`invalid_message`) and, once the author's patience
     * runs out, leaves through the `invalid` branch.
     */
    protected function handleInteractiveNodeInput(FlowState $flowState, FlowNode $node, string $userInput): void
    {
        // Interpolated the same way as when it was sent, so a title built from
        // a variable still matches what the customer actually saw.
        $data = $this->interpolateInteractiveData($node->data ?? [], $flowState);
        $replyId = $this->latestInteractiveReplyId($flowState->conversation);
        $optionId = InteractiveNodes::matchOption($data, $replyId, $userInput);

        // Translated for this customer, who may still type an option the way
        // the author wrote it. Same ids either way, so whichever matches is
        // the same branch.
        if ($optionId === null && FlowLocalization::isLocalized($node)) {
            $original = $this->interpolateInteractiveData($node->getOriginal('data') ?? [], $flowState);
            $optionId = InteractiveNodes::matchOption($original, $replyId, $userInput);
        }

        if ($optionId === null) {
            $this->handleInteractiveMiss($flowState, $node, $data, $replyId, $userInput);

            return;
        }

        $stateData = $flowState->state_data ?? [];
        unset($stateData["_interactive_sent_{$node->id}"], $stateData[InteractiveNodes::attemptsKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        Log::info('FlowExecutor: Interactive option selected', [
            'node_id' => $node->id,
            'option_id' => $optionId,
            'conversation_id' => $flowState->conversation_id,
        ]);

        $this->moveToNextNodeByBranch($flowState, $node, $optionId);
    }

    /**
     * The customer answered something that is not on the menu.
     *
     * Say so, count it, and give up on the menu once the count reaches the
     * node's limit — but only into an edge the author actually drew. Without an
     * `invalid` edge there is nowhere to give up *to*, so the node keeps
     * waiting exactly as it always has; that is what makes this safe for every
     * flow saved before the branch existed.
     *
     * @param  array<string, mixed>  $data  interpolated node data
     */
    protected function handleInteractiveMiss(
        FlowState $flowState,
        FlowNode $node,
        array $data,
        ?string $replyId,
        string $userInput
    ): void {
        $stateData = $flowState->state_data ?? [];
        $attempts = (int) ($stateData[InteractiveNodes::attemptsKey($node->id)] ?? 0) + 1;

        $leaving = $attempts >= InteractiveNodes::invalidAttempts($data)
            && $node->outgoingEdges()->where('condition_value', InteractiveNodes::BRANCH_INVALID)->exists();

        Log::info('FlowExecutor: Interactive reply matched no option', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'reply_id' => $replyId,
            'input' => mb_substr($userInput, 0, 50),
            'attempts' => $attempts,
            'leaving' => $leaving,
        ]);

        // Sent before the branch is taken, so the explanation arrives ahead of
        // whatever the invalid branch does next — which is often a handoff, and
        // "não entendi" landing after "vou te transferir" reads like two bots.
        if (($message = InteractiveNodes::invalidMessage($data)) !== '') {
            // Already interpolated with the rest of the node's copy.
            // A refused explanation must not cost the customer the branch, nor
            // the webhook that brought their reply.
            try {
                $sent = $this->messageService->sendMessage($flowState->conversation, [
                    'message' => $message,
                ]);

                if ($sent) {
                    $sent->update(['sent_by_flow_id' => $flowState->flow_id]);
                    broadcast(new MessageReceived($sent));
                }
            } catch (\Throwable $th) {
                Log::error('FlowExecutor: Failed to send the invalid option message', [
                    'node_id' => $node->id,
                    'conversation_id' => $flowState->conversation_id,
                    'error' => $th->getMessage(),
                ]);
            }
        }

        if (! $leaving) {
            $stateData[InteractiveNodes::attemptsKey($node->id)] = $attempts;
            $flowState->update(['state_data' => $stateData]);

            return;
        }

        unset($stateData["_interactive_sent_{$node->id}"], $stateData[InteractiveNodes::attemptsKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        $this->moveToNextNodeByBranch($flowState, $node, InteractiveNodes::BRANCH_INVALID);
    }

    /**
     * The reply id from the conversation's latest inbound interactive message —
     * WhatsApp Cloud stores the raw webhook entry in `meta`, and the tapped
     * button / row id lives inside it.
     */
    protected function latestInteractiveReplyId(Conversation $conversation): ?string
    {
        $meta = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', SenderType::Incoming)
            ->exceptExternalAutomation()
            ->exceptIncidentHandled()
            ->latest('id')
            ->value('meta');

        $interactive = $meta['changes'][0]['value']['messages'][0]['interactive'] ?? null;

        return InteractiveNodes::replyFromWebhook(is_array($interactive) ? $interactive : null)['id']
            // API Way keeps the whatsmeow event instead.
            ?? ButtonReply::from(is_array($meta['Message'] ?? null) ? $meta['Message'] : null)['id']
            ?? null;
    }

    /**
     * Put the node in front of a customer on a channel that cannot draw
     * buttons: the same options, spelled out as a numbered menu.
     *
     * The rendering — and the reasoning behind it — lives in
     * {@see InteractiveFallback}; here it is only sent. A carousel comes back as
     * several bubbles (one media message per card), so the loop is not an
     * optimisation waiting to happen: it is the shape of the thing.
     *
     * Returns the first bubble that actually went out, which is all the caller
     * needs to know the prompt reached somebody. A later bubble failing leaves
     * a partial menu — worth logging, but not worth pretending the whole node
     * failed and re-sending it on the customer's next message.
     *
     * @param  array<string, mixed>  $data  interpolated node data
     */
    protected function sendInteractiveAsPlainText(FlowState $flowState, Conversation $conversation, array $data): ?Message
    {
        Log::info('FlowExecutor: Interactive node on a channel without buttons, sending a numbered menu', [
            'conversation_id' => $conversation->id,
            'channel' => $conversation->connection->channel->value,
            'interactive_type' => InteractiveNodes::type($data),
        ]);

        $first = null;

        foreach (InteractiveFallback::bubbles($data) as $index => $bubble) {
            // No flow state on purpose: $data arrived already interpolated, and
            // a second pass would re-read {{…}} that a customer's own answer had
            // put into the text. The stamp is applied by hand below instead.
            $message = $this->sendByMessageType($conversation, $bubble);

            if (! $message) {
                Log::error('FlowExecutor: Failed to send an interactive fallback bubble', [
                    'conversation_id' => $conversation->id,
                    'index' => $index,
                    'message_type' => $bubble['message_type'],
                ]);

                continue;
            }

            $message->update(['sent_by_flow_id' => $flowState->flow_id]);
            broadcast(new MessageReceived($message));

            $first ??= $message;
        }

        return $first;
    }

    /**
     * Resolve {{variable}} tokens in every customer-visible string of an
     * interactive node — the texts, the option titles and their descriptions,
     * and a carousel's per-card captions, links and buttons.
     */
    protected function interpolateInteractiveData(array $data, FlowState $flowState): array
    {
        foreach (['header', 'body', 'footer', 'button_label', 'invalid_message'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = $this->interpolateVariables($data[$key], $flowState);
            }
        }

        foreach ((array) ($data['cards'] ?? []) as $ci => $card) {
            foreach (['header_url', 'body', 'button_label', 'button_url'] as $key) {
                if (isset($card[$key]) && is_string($card[$key])) {
                    $data['cards'][$ci][$key] = $this->interpolateVariables($card[$key], $flowState);
                }
            }

            foreach ((array) ($card['buttons'] ?? []) as $bi => $button) {
                if (isset($button['title']) && is_string($button['title'])) {
                    $data['cards'][$ci]['buttons'][$bi]['title'] = $this->interpolateVariables($button['title'], $flowState);
                }
            }
        }

        foreach ((array) ($data['buttons'] ?? []) as $i => $button) {
            if (isset($button['title']) && is_string($button['title'])) {
                $data['buttons'][$i]['title'] = $this->interpolateVariables($button['title'], $flowState);
            }
        }

        foreach ((array) ($data['sections'] ?? []) as $si => $section) {
            if (isset($section['title']) && is_string($section['title'])) {
                $data['sections'][$si]['title'] = $this->interpolateVariables($section['title'], $flowState);
            }

            foreach ((array) ($section['rows'] ?? []) as $ri => $row) {
                foreach (['title', 'description'] as $key) {
                    if (isset($row[$key]) && is_string($row[$key])) {
                        $data['sections'][$si]['rows'][$ri][$key] = $this->interpolateVariables($row[$key], $flowState);
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Execute a Pix key node — send the key, then move on.
     *
     * The card where the channel can draw one (see PixKeyNodes), the same
     * information as text where it cannot, and the text as well when the
     * channel refused the card. That last fall back follows the button rule
     * (InteractiveDelivery): only when nothing can have reached the customer,
     * or they get the key twice.
     *
     * A node whose key is missing or cannot be a key of its type sends
     * nothing and steps aside: a key that does not exist is worse than no key,
     * because the customer would copy it and fail at the bank.
     *
     * When nothing at all went out the flow stays here, like an interactive
     * node: the next message from the customer runs the node again, which is
     * better than carrying on to "send me the receipt" for a key they never got.
     */
    protected function executePixKeyNode(FlowState $flowState, FlowNode $node): void
    {
        $conversation = $flowState->conversation;
        $pix = PixKeyNodes::resolve($this->interpolatePixKeyData($node->data ?? [], $flowState));

        if ($pix === null) {
            Log::warning('FlowExecutor: Pix key node has no usable key, skipping', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'key_type' => PixKeyNodes::keyType($node->data ?? []),
            ]);

            $this->moveToNextNode($flowState, $node);

            return;
        }

        try {
            $channel = $conversation->connection->channel;
            $native = PixKeyNodes::nativeOn($channel, $pix);
            $sent = null;

            if ($native) {
                // API Way's card carries no text, so the message is its own
                // bubble — before the card, the order it is read in. The Cloud
                // API's order holds the message itself.
                if ($channel !== Channel::WhatsappOfficial && $pix['message'] !== '') {
                    $this->sendFlowText($flowState, $conversation, $pix['message']);
                }

                try {
                    $sent = $this->messageService->sendPixKey($conversation, $pix);
                } catch (\Throwable $th) {
                    if (! InteractiveDelivery::canFallBack($th)) {
                        throw $th;
                    }

                    Log::warning('FlowExecutor: Pix card refused, sending the key as text', [
                        'node_id' => $node->id,
                        'conversation_id' => $conversation->id,
                        'channel' => $channel->value,
                        'error' => $th->getMessage(),
                    ]);

                    // The message already went out ahead of the card on API Way;
                    // saying it twice is the one thing the fall back must not do.
                    if ($channel !== Channel::WhatsappOfficial) {
                        $pix['message'] = '';
                    }

                    $native = false;
                }
            }

            if ($native && $sent) {
                $sent->update(['sent_by_flow_id' => $flowState->flow_id]);
                broadcast(new MessageReceived($sent));
            }

            if (! $native) {
                $sent = null;

                foreach (PixKeyNodes::textBubbles($pix) as $bubble) {
                    $sent = $this->sendFlowText($flowState, $conversation, $bubble) ?? $sent;
                }
            }

            if (! $sent) {
                Log::error('FlowExecutor: Failed to send the Pix key', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                ]);

                return;
            }

            Log::info('FlowExecutor: Pix key sent', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'key_type' => $pix['key_type'],
                'as_card' => $native,
            ]);
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing Pix key node', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'error' => $th->getMessage(),
            ]);

            return;
        }

        $this->moveToNextNode($flowState, $node);
    }

    /**
     * One text bubble from a flow: stamped as the flow's and announced to the
     * panel. Null when the channel did not take it.
     *
     * $text arrives already interpolated — a second pass would re-read {{…}}
     * that a customer's own answer had put into it.
     */
    protected function sendFlowText(FlowState $flowState, Conversation $conversation, string $text): ?Message
    {
        $message = $this->messageService->sendMessage($conversation, ['message' => $text]);

        if ($message) {
            $message->update(['sent_by_flow_id' => $flowState->flow_id]);
            broadcast(new MessageReceived($message));
        }

        return $message;
    }

    /** {{variable}} in every field of a Pix key node that reaches the customer. */
    protected function interpolatePixKeyData(array $data, FlowState $flowState): array
    {
        foreach (['key', 'merchant_name', 'amount', 'message', 'image_url', 'description'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = $this->interpolateVariables($data[$field], $flowState);
            }
        }

        return $data;
    }

    /**
     * Execute a tagging node — add or remove tags, on the conversation or on
     * the person.
     *
     * `target` decides which, and its default is `conversation`: every node
     * written before contact tags existed has no such key, and a flow that
     * quietly started writing permanent labels on customers because the engine
     * was upgraded would be a change nobody asked for.
     */
    protected function executeTaggingNode(FlowState $flowState, FlowNode $node): void
    {
        try {
            $conversation = $flowState->conversation;
            $data = $node->data;

            $action = $data['action'] ?? 'add';
            $tagIds = $data['tags'] ?? [];
            $target = ($data['target'] ?? 'conversation') === 'contact' ? 'contact' : 'conversation';

            if (empty($tagIds)) {
                Log::warning('FlowExecutor: No tags provided for tagging node', [
                    'node_id' => $node->id,
                ]);
                $this->moveToNextNode($flowState, $node);

                return;
            }

            Log::info('FlowExecutor: Executing tagging node', [
                'node_id' => $node->id,
                'action' => $action,
                'target' => $target,
                'tag_ids' => $tagIds,
                'conversation_id' => $conversation->id,
            ]);

            if ($target === 'contact') {
                $this->applyContactTags($conversation, $action, $tagIds);
            } elseif ($action === 'add') {
                // Add tags to conversation (sync will only add tags that don't exist)
                $conversation->tags()->syncWithoutDetaching($tagIds);

                Log::info('FlowExecutor: Tags added to conversation', [
                    'conversation_id' => $conversation->id,
                    'tag_ids' => $tagIds,
                ]);
            } elseif ($action === 'remove') {
                // Remove tags from conversation
                $conversation->tags()->detach($tagIds);

                Log::info('FlowExecutor: Tags removed from conversation', [
                    'conversation_id' => $conversation->id,
                    'tag_ids' => $tagIds,
                ]);
            }

            // Move to next node
            $this->moveToNextNode($flowState, $node);

        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing tagging node', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);

            // Continue flow even on error
            $this->moveToNextNode($flowState, $node);
        }
    }

    /**
     * The `target: contact` half of the tagging node.
     *
     * Routed through ContactTags rather than `$contact->tags()` directly for
     * the propagation: a tag written here has to reach the inbox rows of every
     * agent watching, and every thread this person already has, which is a
     * broadcast and a timestamp bump — neither of which a pivot write does.
     *
     * A conversation with no contact is not an error worth stopping a flow
     * over. It happens (a thread whose contact row was merged away), and the
     * honest response is to skip the node, not to strand the customer.
     *
     * @param  array<int, mixed>  $tagIds
     */
    private function applyContactTags(Conversation $conversation, string $action, array $tagIds): void
    {
        $contact = $conversation->contact;

        if ($contact === null) {
            Log::warning('FlowExecutor: Tagging node targets the contact, but the conversation has none', [
                'conversation_id' => $conversation->id,
            ]);

            return;
        }

        $contactTags = new ContactTags;

        if ($action === 'remove') {
            $contactTags->remove($contact, $tagIds);
        } else {
            $contactTags->add($contact, $tagIds);
        }

        Log::info('FlowExecutor: Contact tags updated', [
            'contact_id' => $contact->id,
            'action' => $action,
            'tag_ids' => $tagIds,
        ]);
    }

    /**
     * Execute a Status node — close the conversation.
     *
     * Terminal by design, and the node is drawn without an output handle to say
     * so. Resolving is what ends a conversation, so a node wired after this one
     * would be a promise the engine cannot keep: executeFromNode refuses to run
     * in a conversation that is no longer flow-eligible, and Resolved is not.
     */
    protected function executeStatusNode(FlowState $flowState, FlowNode $node): void
    {
        $value = $node->data['value'] ?? null;

        // Only Resolved is authorable (see NodeType::data). Anything else is a
        // node from before that was settled, and guessing which status its
        // author meant is worse than leaving the conversation alone.
        if ($value !== ConversationStatus::Resolved->value) {
            Log::warning('FlowExecutor: Status node has no status to set, skipping', [
                'node_id' => $node->id,
                'value' => $value,
            ]);

            $this->moveToNextNode($flowState, $node);

            return;
        }

        $conversation = $flowState->conversation;

        if ($conversation->status === ConversationStatus::Resolved) {
            Log::info('FlowExecutor: Status node reached an already-resolved conversation', [
                'conversation_id' => $conversation->id,
            ]);

            return;
        }

        // No actor, because nobody clicked anything: ConversationObserver turns
        // this save into the thread's own "Status: pending → resolved" note, and
        // the version of that sentence without a name is the honest one.
        $conversation->markResolved();

        // Reaching the node the author wired as the end is not the same event as
        // a human interrupting the bot, which is what the observer's stopFlow
        // records — hence Completed, written after the save so it is the state
        // that survives.
        $flowState->update([
            'status' => FlowStateStatus::Completed,
            'completed_at' => now(),
        ]);

        broadcast(new ConversationUpdated($conversation->fresh()));

        // Terminal node: nothing follows it, so nothing will supersede the
        // "executing" line this node emitted on its way in. Clear it here —
        // stopFlow() is not on this path, the flow completed rather than
        // being interrupted.
        LiveActivity::idle($conversation);

        Log::info('FlowExecutor: Conversation resolved by status node', [
            'conversation_id' => $conversation->id,
            'node_id' => $node->id,
            'flow_state_id' => $flowState->id,
        ]);
    }

    /**
     * Execute an Action node — do something to the conversation itself.
     *
     * The three actions differ in who ends up holding the conversation, and
     * that is what decides whether the flow continues: assigning names a
     * person, transferring names the queue, and a note names nobody.
     */
    protected function executeActionNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $type = $data['type'] ?? null;
        $parameters = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];

        try {
            $handedOver = match ($type) {
                ActionNodes::ASSIGN_AGENT => $this->assignConversationToAgent($flowState, $node, $parameters),
                ActionNodes::TRANSFER_HUMAN => $this->transferConversationToQueue($flowState),
                ActionNodes::INTERNAL_NOTE => $this->writeInternalNote($flowState, $node, $parameters),
                ActionNodes::CREATE_LEAD => $this->createLeadFromFlow($flowState, $node, $parameters),
                ActionNodes::CREATE_TASK => $this->createTaskFromFlow($flowState, $node, $parameters),
                default => $this->skipUnconfiguredAction($node, $type),
            };

            if ($handedOver) {
                return;
            }
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing action node', [
                'node_id' => $node->id,
                'action' => $type,
                'error' => $th->getMessage(),
            ]);
        }

        // Nobody took the conversation — a note, a node its author never
        // finished, or one that threw. The flow carries on for the same reason
        // the tagging node does: a side effect failing is not a reason to
        // strand the customer halfway through.
        $this->moveToNextNode($flowState, $node);
    }

    /**
     * Assign the conversation to one named agent.
     *
     * Returns true once somebody owns the conversation — the agent on the node,
     * or the queue when that agent cannot take it. False means the node was
     * never configured and the flow should carry on past it.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function assignConversationToAgent(FlowState $flowState, FlowNode $node, array $parameters): bool
    {
        $agentId = (int) ($parameters['agent_id'] ?? 0);

        if ($agentId <= 0) {
            // Not a runtime condition — the node is half-finished, and the same
            // rule applies as to an interactive node with no options: skip it
            // rather than act on a blank.
            Log::warning('FlowExecutor: Action node has no agent to assign to, skipping', [
                'node_id' => $node->id,
            ]);

            return false;
        }

        $conversation = $flowState->conversation;
        $connection = $conversation->connection;

        $agent = User::where('tenant_id', $connection?->tenant_id)->find($agentId);

        // Connection access is the product's real boundary, not a UI filter:
        // revoking it is meant to close the threads an agent still holds, so
        // handing them a new one here would walk straight around it.
        if (! $agent || ! $agent->canAccessConnection($conversation->connection_id)) {
            Log::warning('FlowExecutor: Assign-agent target unavailable, handing to the queue', [
                'node_id' => $node->id,
                'agent_id' => $agentId,
                'conversation_id' => $conversation->id,
                'reason' => $agent ? 'no_connection_access' : 'agent_missing',
            ]);

            $this->transferToHuman($flowState, ActionNodes::REASON_AGENT_UNAVAILABLE);

            return true;
        }

        // Presence is the one condition the author gets to overrule, because it
        // is about the shift rather than about the account. Assigning to an
        // empty chair leaves a customer waiting on somebody who is not coming,
        // while the queue they would land in instead is watched by everyone —
        // the same reasoning that gates LastAgentRouter.
        if (ActionNodes::unavailableMode($parameters) === ActionNodes::UNAVAILABLE_QUEUE && ! $agent->isOnline()) {
            Log::info('FlowExecutor: Assign-agent target is offline, handing to the queue', [
                'node_id' => $node->id,
                'agent_id' => $agent->id,
                'conversation_id' => $conversation->id,
            ]);

            $this->transferToHuman($flowState, ActionNodes::REASON_AGENT_OFFLINE);

            return true;
        }

        // The status note is suppressed because the assignment note below says
        // strictly more: it names the agent as well as implying pending →
        // active. Same call ConversationController::applyAccept makes.
        ConversationObserver::withoutStatusNote(function () use ($conversation, $agent) {
            $conversation->forceFill([
                'user_id' => $agent->id,
                'status' => ConversationStatus::Active,
                'needs_human' => false,
            ])->save();
        });

        // Belt and braces: the observer already stops the flow on the way out of
        // pending or ai_handling, and the bot has to fall silent either way.
        $this->stopFlow($conversation);

        // Written before the broadcast so the inbox row lands on its final
        // preview instead of flickering through the previous message.
        SystemMessage::info(
            $conversation,
            "The flow assigned this conversation to {$agent->name}.",
            ActionNodes::INFO_ASSIGNED_BY_FLOW,
            ['to' => $agent->name],
        );

        broadcast(new ConversationUpdated($conversation->fresh()));

        Log::info('FlowExecutor: Conversation assigned to an agent by the flow', [
            'conversation_id' => $conversation->id,
            'node_id' => $node->id,
            'agent_id' => $agent->id,
        ]);

        return true;
    }

    /**
     * Open a CRM lead for the person in this conversation, with nobody in
     * charge yet: deciding who works it is what a CRM automation on "lead
     * created" (or a person) is for. A person who already has an open lead
     * keeps the one they have — a flow that runs on every visit must not
     * open a lead per visit.
     *
     * Always returns false: nobody was handed the conversation.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function createLeadFromFlow(FlowState $flowState, FlowNode $node, array $parameters): bool
    {
        $conversation = $flowState->conversation;

        if (! $this->crmAvailable($conversation, $node)) {
            return false;
        }

        $customer = CrmSubjects::customerOfConversation($conversation);

        $open = Lead::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', array_values(array_filter(
                LeadStatus::values(),
                fn ($status) => LeadStatus::from($status)->isOpen(),
            )))
            ->exists();

        if ($open) {
            Log::info('FlowExecutor: Customer already has an open lead, not creating another', [
                'conversation_id' => $conversation->id,
                'customer_id' => $customer->id,
                'node_id' => $node->id,
            ]);

            return false;
        }

        $title = trim($this->interpolateVariables((string) ($parameters['lead_title'] ?? ''), $flowState)) ?: $customer->name;
        $value = isset($parameters['lead_value_cents']) && is_numeric($parameters['lead_value_cents']) ? (int) $parameters['lead_value_cents'] : null;

        $lead = CrmTimeline::attributing(
            ['flow' => $flowState->flow?->name, 'flow_id' => $flowState->flow_id],
            fn () => app(LeadService::class)->createForConversation($conversation, [
                'title' => mb_substr($title, 0, 255),
                'value_cents' => $value,
            ]),
        );

        SystemMessage::info($conversation, "A lead was opened: {$lead->title}.", ActionNodes::INFO_LEAD_CREATED, ['title' => $lead->title]);

        // {{lead_id}} for a later step (an HTTP call, a note).
        $flowState->update(['state_data' => array_merge($flowState->state_data ?? [], ['lead_id' => (string) $lead->id])]);

        return false;
    }

    /**
     * A CRM follow-up task about the person in this conversation.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function createTaskFromFlow(FlowState $flowState, FlowNode $node, array $parameters): bool
    {
        $conversation = $flowState->conversation;

        if (! $this->crmAvailable($conversation, $node)) {
            return false;
        }

        $title = trim($this->interpolateVariables((string) ($parameters['task_title'] ?? ''), $flowState));

        if ($title === '') {
            Log::warning('FlowExecutor: Action node has no task title, skipping', ['node_id' => $node->id]);

            return false;
        }

        $tenantId = (int) $conversation->connection->tenant_id;
        $customer = CrmSubjects::customerOfConversation($conversation);
        $days = max(0, min(ActionNodes::MAX_TASK_DAYS, (int) ($parameters['task_due_in_days'] ?? 1)));
        $timezone = $conversation->connection->tenant?->displayTimezone() ?? config('app.timezone');
        $due = now($timezone)->addDays($days)->setTime(17, 0);
        $assignee = isset($parameters['task_assignee_id'])
            // Someone who left gets no task: it is created unassigned instead.
            ? User::active()->where('tenant_id', $tenantId)->whereKey($parameters['task_assignee_id'])->value('id')
            : null;

        $task = CrmTimeline::attributing(
            ['flow' => $flowState->flow?->name, 'flow_id' => $flowState->flow_id],
            fn () => app(TaskService::class)->createFor($tenantId, $customer, $conversation->id, [
                'title' => mb_substr($title, 0, 255),
                'due_at' => $due->isPast() ? now()->addHour() : $due->utc(),
                'assignee_user_id' => $assignee,
            ], null),
        );

        SystemMessage::info($conversation, "A follow-up task was created: {$task->title}.", ActionNodes::INFO_TASK_CREATED, ['title' => $task->title]);

        return false;
    }

    /** The CRM actions need the `crm` plan feature and a person (not a group). */
    protected function crmAvailable(Conversation $conversation, FlowNode $node): bool
    {
        if ($conversation->isGroup()) {
            return false;
        }

        $tenant = $conversation->connection?->tenant;

        if (config('services.billing.enforce') && (! $tenant || ! app(SubscriptionGate::class)->feature($tenant, 'crm'))) {
            Log::info('FlowExecutor: CRM action skipped, the plan has no CRM', ['node_id' => $node->id]);

            return false;
        }

        return true;
    }

    /**
     * Put the conversation in the unassigned human queue and ring for an agent.
     *
     * Reuses the AI node's handoff so the two are the same event: needs_human,
     * back to Pending, the bot silenced, and ConversationHandoff broadcast so
     * every open dashboard toasts and the "needs an agent" badge appears. Before
     * this action existed that was reachable only through an AI Agent node, so a
     * flow with no AI in it had no way at all to ask for a person.
     */
    protected function transferConversationToQueue(FlowState $flowState): bool
    {
        $this->transferToHuman($flowState, ActionNodes::REASON_REQUESTED);

        return true;
    }

    /**
     * Write a line into the thread that the customer never sees.
     *
     * Stored with no code, so the SPA renders the body as-is: the sentence was
     * written by the tenant, in the tenant's own language, and a translation
     * table has nothing to add to it.
     *
     * Always returns false — a note hands the conversation to nobody, so it is
     * the one action the flow continues past.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function writeInternalNote(FlowState $flowState, FlowNode $node, array $parameters): bool
    {
        $text = trim($this->interpolateVariables((string) ($parameters['note'] ?? ''), $flowState));

        if ($text === '') {
            Log::warning('FlowExecutor: Action node has an empty internal note, skipping', [
                'node_id' => $node->id,
            ]);

            return false;
        }

        SystemMessage::info($flowState->conversation, $text);

        Log::info('FlowExecutor: Internal note written by flow', [
            'conversation_id' => $flowState->conversation_id,
            'node_id' => $node->id,
        ]);

        return false;
    }

    /**
     * An action node whose author never picked an action. Skipped, not failed:
     * an unfinished node should be invisible to the customer, not a dead end.
     */
    protected function skipUnconfiguredAction(FlowNode $node, mixed $type): bool
    {
        Log::warning('FlowExecutor: Action node has no action selected, skipping', [
            'node_id' => $node->id,
            'action' => $type,
        ]);

        return false;
    }

    /**
     * Execute an HTTP Request node.
     *
     * Interpolates {{variable}} tokens (from flow state) into the URL, header
     * values and body, fires the request, stores mapped response fields into
     * flow state, then branches to the "success" edge (2xx) or "error" edge
     * (non-2xx / timeout / exception). A missing branch edge ends this path
     * gracefully rather than failing the whole flow.
     */
    protected function executeHttpNode(FlowState $flowState, FlowNode $node): void
    {
        // The request itself — the address check, the redirect guard, the
        // timeout clamp and the response mapping — lives in HttpRequestNodes,
        // shared with the builder's test panel so a test makes exactly the
        // call a customer's flow would. It never throws.
        $result = HttpRequestNodes::perform(
            $node->data ?? [],
            fn (string $template) => $this->interpolateVariables($template, $flowState),
            // Announced before the call, not after: a third-party endpoint that
            // hangs for its full timeout is precisely the pause this is here to
            // explain, and by the time the response lands there is nothing left
            // to wait for.
            fn (string $method, string $url) => LiveActivity::flowHttp($flowState->conversation, $node, $method, $url),
            ['node_id' => $node->id, 'flow_id' => $node->flow_id],
        );

        try {
            // Only an answered call maps anything. Re-read state in case a
            // mapping key overlaps with something set earlier in this run.
            if ($result['status'] !== null) {
                $stateData = $flowState->fresh()->state_data ?? ($flowState->state_data ?? []);

                foreach ($result['mapped'] as $variable => $value) {
                    $stateData[$variable] = $value;
                }

                $flowState->update(['state_data' => $stateData]);
            }

            Log::info('FlowExecutor: HTTP node executed', [
                'node_id' => $node->id,
                'method' => $result['method'],
                'status' => $result['status'],
                'branch' => $result['branch'],
                'error' => $result['error'],
            ]);

            $this->moveToNextNodeByBranch($flowState, $node, $result['branch']);
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing HTTP node, taking error branch', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);

            $this->moveToNextNodeByBranch($flowState, $node, 'error');
        }
    }

    /**
     * Replace {{token}} placeholders in a template with values resolved from the
     * flow context. This is the flow engine's only string-interpolation
     * mechanism — used for HTTP node url/headers/body and for the text of
     * Message/Response nodes sent to the conversation.
     *
     * Supported tokens (unknown tokens resolve to an empty string):
     *   {{judul}}              → flow state variable "judul" (bare = variable.*)
     *   {{variable.judul}}     → same as above, explicit
     *   {{contact.name}}       → the contact's field
     *   {{conversation.status}}→ the conversation's field
     */
    protected function interpolateVariables(string $template, FlowState $flowState): string
    {
        if ($template === '' || ! str_contains($template, '{{')) {
            return $template;
        }

        return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', function ($matches) use ($flowState) {
            $value = $this->resolveTemplateToken($flowState, $matches[1]);

            if (is_array($value)) {
                return json_encode($value);
            }

            return $value === null ? '' : (string) $value;
        }, $template);
    }

    /**
     * Resolve a single {{token}} to its value. A bare key (no dot) is treated as
     * a flow-state variable; a dotted key delegates to getFieldValue() so
     * contact.*, conversation.* and variable.* all work the same in templates
     * as they do in Condition nodes.
     */
    protected function resolveTemplateToken(FlowState $flowState, string $key)
    {
        if (! str_contains($key, '.')) {
            return $flowState->state_data[$key] ?? null;
        }

        return $this->getFieldValue($flowState, $key);
    }

    /**
     * Move to the next node along a named branch edge (e.g. 'success'/'error'
     * for an HTTP node), matched against the edge's condition_value. A missing
     * branch edge ends this path quietly — an unwired branch is a valid design.
     */
    protected function moveToNextNodeByBranch(FlowState $flowState, FlowNode $currentNode, string $branch): void
    {
        $edge = $currentNode->outgoingEdges()
            ->where('condition_value', $branch)
            ->first();

        if (! $edge) {
            Log::info('FlowExecutor: No edge for branch, flow path ends (flow state preserved)', [
                'node_id' => $currentNode->id,
                'branch' => $branch,
                'flow_state_id' => $flowState->id,
            ]);

            return;
        }

        $this->followEdge($flowState, $edge, ['branch' => $branch]);
    }

    /**
     * Walk one edge: point the flow state at its target and run it.
     *
     * Every "move to the next node" in this class ends here, whichever way it
     * chose the edge — so a dangling target is reported the same way once,
     * rather than in five places that could drift apart.
     *
     * @param  array<string, mixed>  $logContext
     */
    protected function followEdge(FlowState $flowState, FlowEdge $edge, array $logContext = []): void
    {
        $nextNode = FlowNode::find($edge->target_node_id);

        if (! $nextNode) {
            $flowState->update([
                'status' => FlowStateStatus::Failed,
                'completed_at' => now(),
            ]);

            Log::error('FlowExecutor: Next node not found (flow state preserved)', $logContext + [
                'edge_id' => $edge->id,
                'target_node_id' => $edge->target_node_id,
                'flow_state_id' => $flowState->id,
                'status' => 'failed',
            ]);

            return;
        }

        $flowState->update(['current_node_id' => $nextNode->id]);

        Log::info('FlowExecutor: Moved to next node', $logContext + [
            'next_node_id' => $nextNode->id,
            'next_node_type' => $nextNode->type->value,
        ]);

        $this->executeFromNode($flowState, $nextNode);
    }

    /**
     * Execute a condition node - evaluate condition and branch to TRUE or FALSE path
     */
    protected function executeConditionNode(FlowState $flowState, FlowNode $node): void
    {
        try {
            $conversation = $flowState->conversation;
            $data = $node->data;

            $field = $data['field'] ?? '';
            $operator = $data['operator'] ?? 'equals';
            $expectedValue = $this->interpolateVariables((string) ($data['value'] ?? ''), $flowState);

            Log::info('FlowExecutor: Evaluating condition', [
                'node_id' => $node->id,
                'field' => $field,
                'operator' => $operator,
                'expected_value' => $expectedValue,
            ]);

            // Evaluate the condition
            $result = $this->evaluateCondition($flowState, $field, $operator, $expectedValue);

            Log::info('FlowExecutor: Condition evaluated', [
                'node_id' => $node->id,
                'result' => $result ? 'true' : 'false',
            ]);

            // Move to the appropriate branch (true or false)
            $this->moveToNextNodeByCondition($flowState, $node, $result);

        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error executing condition node', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);

            // On error, treat as false condition
            $this->moveToNextNodeByCondition($flowState, $node, false);
        }
    }

    /**
     * Evaluate a condition based on field, operator, and value
     */
    protected function evaluateCondition(FlowState $flowState, string $field, string $operator, $expectedValue): bool
    {
        // Get the actual value from the field
        $actualValue = $this->getFieldValue($flowState, $field);

        Log::debug('FlowExecutor: Condition comparison', [
            'field' => $field,
            'actual_value' => $actualValue,
            'operator' => $operator,
            'expected_value' => $expectedValue,
        ]);

        // Evaluate based on operator
        return match ($operator) {
            'equals' => $actualValue == $expectedValue,
            'not_equals' => $actualValue != $expectedValue,
            'contains' => is_string($actualValue) && str_contains($actualValue, $expectedValue),
            'not_contains' => is_string($actualValue) && ! str_contains($actualValue, $expectedValue),
            'greater_than' => is_numeric($actualValue) && is_numeric($expectedValue) && $actualValue > $expectedValue,
            'less_than' => is_numeric($actualValue) && is_numeric($expectedValue) && $actualValue < $expectedValue,
            'is_empty' => empty($actualValue),
            'is_not_empty' => ! empty($actualValue),
            default => false,
        };
    }

    /**
     * Get field value from conversation, contact, or state data
     */
    protected function getFieldValue(FlowState $flowState, string $field)
    {
        $conversation = $flowState->conversation;
        $parts = explode('.', $field);

        if (count($parts) < 2) {
            return null;
        }

        $source = $parts[0]; // 'variable', 'contact', 'conversation', 'service_hours'
        $key = $parts[1];

        return match ($source) {
            // Use the full remainder (collapsing legacy repeated "variable."
            // prefixes) so "variable.x" and "variable.variable.x" both read
            // state_data['x'].
            'variable' => $flowState->state_data[preg_replace('/^(?:variable\.)+/', '', $field)] ?? null,
            'contact' => $this->contactField($conversation->contact, $key),
            'conversation' => $this->plainValue($conversation->{$key} ?? null),
            // "service_hours.is_open" → "true"/"false" so a Condition node can
            // branch on whether the conversation's connection is currently
            // within its service hours.
            'service_hours' => $key === 'is_open'
                ? (BusinessHours::isOpen($conversation->connection) ? 'true' : 'false')
                : null,
            default => null,
        };
    }

    /**
     * A contact field, the way a flow reads it.
     *
     * `phone` and `email` are not columns: a contact only has the address its
     * channel knows it by. ContactIdentity already decides when that address
     * is a phone (WhatsApp) or an e-mail (the e-mail channel), and leaves both
     * empty everywhere else — so a Telegram chat id never reaches a customer
     * as "your phone". Reading the property instead returned null for every
     * contact on every channel: the variable picker offered {{contact.phone}}
     * and the flow always sent a blank.
     */
    protected function contactField(?Contact $contact, string $key)
    {
        if (! $contact) {
            return null;
        }

        if ($key === 'phone' || $key === 'email') {
            return ContactIdentity::for($contact)[$key] ?? null;
        }

        return $this->plainValue($contact->{$key} ?? null);
    }

    /**
     * An enum-cast attribute read as the value it is stored as.
     *
     * `conversations.status` comes back as an enum instance: a condition
     * comparing it with "pending" was always false (an object is never equal
     * to a string), and interpolating it into a message threw instead of
     * sending — {{conversation.status}} broke the node it was used in.
     */
    protected function plainValue($value)
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    /**
     * Validate user input based on validation type
     */
    protected function validateInput(string $input, ?string $validationType): bool
    {
        if (! $validationType || $validationType === 'any') {
            return true; // Accept any input
        }

        return match ($validationType) {
            'number' => is_numeric($input),
            'email' => filter_var($input, FILTER_VALIDATE_EMAIL) !== false,
            'phone' => $this->validatePhoneNumber($input),
            default => true,
        };
    }

    /**
     * Validate phone number (basic validation)
     */
    protected function validatePhoneNumber(string $phone): bool
    {
        // Remove common phone number characters
        $cleaned = preg_replace('/[^0-9+]/', '', $phone);

        // Check if it has at least 8 digits (minimum valid phone length)
        // and starts with + or digit
        return strlen($cleaned) >= 8 && preg_match('/^[+]?[0-9]{8,}$/', $cleaned);
    }

    /**
     * Move to next node based on condition result (TRUE or FALSE branch)
     */
    protected function moveToNextNodeByCondition(FlowState $flowState, FlowNode $currentNode, bool $conditionResult): void
    {
        // Find the edge with matching condition_value
        $conditionValue = $conditionResult ? 'true' : 'false';

        $edge = $currentNode->outgoingEdges()
            ->where('condition_value', $conditionValue)
            ->first();

        if (! $edge) {
            // No edge found for this condition result
            $flowState->update([
                'status' => FlowStateStatus::Failed,
                'completed_at' => now(),
            ]);

            Log::error('FlowExecutor: No edge found for condition result (flow state preserved)', [
                'node_id' => $currentNode->id,
                'condition_result' => $conditionValue,
                'flow_state_id' => $flowState->id,
            ]);

            return;
        }

        $this->followEdge($flowState, $edge, ['condition_result' => $conditionValue]);
    }

    /**
     * Move to the next node in the flow and execute it
     */
    protected function moveToNextNode(FlowState $flowState, FlowNode $currentNode): void
    {
        // Find the next node via edge
        $edge = $currentNode->outgoingEdges()->first();

        if (! $edge) {
            // No next node, flow ends
            Log::info('FlowExecutor: Flow completed (no next node, flow state preserved)', [
                'flow_state_id' => $flowState->id,
                'current_node_id' => $currentNode->id,
            ]);

            // Don't delete flow state - preserve context data for completed flows
            return;
        }

        $this->followEdge($flowState, $edge);
    }

    /**
     * Stop a flow for a conversation (called when admin accepts)
     * Note: Flow state is preserved for context data
     */
    public function stopFlow(Conversation $conversation): void
    {
        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        if ($flowState) {
            // Mark flow as stopped with timestamp
            $flowState->update([
                'status' => FlowStateStatus::Stopped,
                'completed_at' => now(),
            ]);

            Log::info('FlowExecutor: Flow stopped due to admin handover (flow state preserved)', [
                'conversation_id' => $conversation->id,
                'flow_state_id' => $flowState->id,
                'current_node_id' => $flowState->current_node_id,
                'status' => 'stopped',
            ]);

            // Whatever the flow was announcing, it is no longer true. Covers
            // the handoff path too: transferToHuman() ends up here.
            LiveActivity::idle($conversation);

            // Said to the customer rather than to the agents, and for that
            // reason worth more care: an agent who presses "Assumir da IA"
            // leaves a thread that is still eligible for a flow, so the
            // refresher would happily keep the bot typing over them until its
            // deadline. Both are idempotent — the turn's own `finally` usually
            // gets here first.
            $this->clearAiHoldingMessage($conversation);
            AiTypingPresence::stop($conversation);

            // Don't delete flow state - preserve context data
            // Flow will automatically stop executing due to status check
        }

        // Every caller today has already moved the conversation out of the AI
        // (accept, handoff, resolve). One that has not would leave a thread in
        // the AI tab with nothing behind it that will ever answer.
        $this->releaseAiHandling($conversation);
    }

    /** Where a paused flow keeps what it needs to pick its current node back up. */
    protected const PAUSE_KEY = '_paused';

    /**
     * Pause the flow a person asked to pause — and keep it resumable.
     *
     * Not stopFlow(): that one means somebody took the conversation, and it is
     * final. A paused flow stays on its node with its variables, answers
     * nobody, and waits for resumePausedFlow(). The conversation stays in the
     * queue; nothing is assigned to whoever pressed the button.
     *
     * Every timer the flow had running (a message sequence, an interval, a
     * reply timeout) finds the flow not Running when it fires and stands down,
     * clearing its own claim on the way. What those claims knew is therefore
     * copied aside here, before any of them can fire.
     *
     * @return bool whether there was a running flow to pause
     */
    public function pauseFlow(Conversation $conversation): bool
    {
        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        if (! $flowState || $flowState->status !== FlowStateStatus::Running) {
            return false;
        }

        $stateData = $flowState->state_data ?? [];
        $nodeId = (int) $flowState->current_node_id;
        $chain = $stateData[$this->messageChainKey($nodeId)] ?? null;

        $stateData[self::PAUSE_KEY] = [
            'node_id' => $nodeId,
            'message_index' => is_array($chain) && isset($chain['index']) ? (int) $chain['index'] : null,
        ];

        $flowState->update([
            'status' => FlowStateStatus::Paused,
            'state_data' => $stateData,
        ]);

        LiveActivity::idle($conversation);
        $this->clearAiHoldingMessage($conversation);
        AiTypingPresence::stop($conversation);
        FlowPresence::stop($conversation);

        // A paused AI node answers nobody, so the thread must not sit in the
        // AI tab as if it did.
        $this->releaseAiHandling($conversation);

        Log::info('FlowExecutor: Flow paused by a person', [
            'conversation_id' => $conversation->id,
            'flow_state_id' => $flowState->id,
            'current_node_id' => $nodeId,
        ]);

        return true;
    }

    /**
     * Resume a paused flow from the node it was paused on.
     *
     * Nodes that wait for the customer (reply, menu, AI) need nothing but the
     * status: the next message moves them. Nodes that wait for a clock or a
     * gateway lost their wake-up while paused, so each gets it back here — and
     * none of them is re-run in a way that would repeat what the customer
     * already received or was already charged for.
     *
     * @return bool whether a paused flow was resumed
     */
    public function resumePausedFlow(Conversation $conversation): bool
    {
        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        if (! $flowState
            || $flowState->status !== FlowStateStatus::Paused
            || $conversation->isGroup()
            || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return false;
        }

        $node = $flowState->currentNode;
        $this->localize($flowState, $node);

        if (! $node) {
            // The step it was paused on was deleted from the flow meanwhile.
            $this->endFlowHere($flowState, FlowStateStatus::Failed);

            return false;
        }

        $stateData = $flowState->state_data ?? [];
        $paused = is_array($stateData[self::PAUSE_KEY] ?? null) ? $stateData[self::PAUSE_KEY] : [];
        $samePlace = (int) ($paused['node_id'] ?? 0) === (int) $node->id;
        unset($stateData[self::PAUSE_KEY]);

        $flowState->update([
            'status' => FlowStateStatus::Running,
            'state_data' => $stateData,
        ]);

        Log::info('FlowExecutor: Paused flow resumed by a person', [
            'conversation_id' => $conversation->id,
            'flow_state_id' => $flowState->id,
            'current_node_id' => $node->id,
            'node_type' => $node->type->value,
        ]);

        if ($node->type === NodeType::Message) {
            // Mid-sequence: carry on with the bubble that was next, at once —
            // its pause was spent (and then some) while the flow was paused.
            $this->clearMessageChain($flowState, $node->id);
            $items = MessageNodes::items($node->data ?? []);
            $index = $samePlace ? ($paused['message_index'] ?? null) : null;

            if ($index !== null && isset($items[(int) $index])) {
                $this->startMessageChain($flowState, $node, $items, (int) $index, 0);
            } else {
                $this->finishMessageNode($flowState, $node);
            }

            return true;
        }

        if ($node->type === NodeType::Interval) {
            // The clock starts again: how much of the wait was left is not
            // something the author's "wait 10 minutes" can answer either way.
            $this->clearIntervalClaim($flowState, $node->id);
            $this->executeFromNode($flowState, $node);

            return true;
        }

        if ($node->type === NodeType::Call) {
            // Never dial again: the call happened before the pause, whatever
            // came of it, and ringing somebody twice is not resuming.
            unset($stateData[CallNodes::claimKey($node->id)]);

            if (($stateData[CallNodes::VARIABLE] ?? null) === CallNodes::STATUS_RINGING) {
                $stateData[CallNodes::VARIABLE] = CallNodes::STATUS_UNKNOWN;
            }

            $flowState->update(['state_data' => $stateData]);
            $this->finishCallNode($flowState, $node);

            return true;
        }

        if ($node->type === NodeType::WaitResponse
            && array_key_exists(WaitResponseNodes::parkedKey($node->id), $stateData)) {
            $this->armWaitResponseTimeout($flowState, $node);

            return true;
        }

        // A charge or an invoice that settled while the flow was paused found
        // nobody waiting. Nothing will announce it a second time.
        if ($node->type === NodeType::Payment && ($paymentId = $this->pendingPaymentId($flowState, $node)) !== null) {
            $payment = FlowPayment::find($paymentId);

            if ($payment && $payment->status->isFinal()) {
                $this->resumeFromPayment($payment);
            }

            return true;
        }

        if ($node->type === NodeType::Invoice && ($invoiceId = $this->pendingInvoiceId($flowState, $node)) !== null) {
            $invoice = FlowInvoice::find($invoiceId);

            if ($invoice && $invoice->status->isFinal()) {
                $this->resumeFromInvoice($invoice);
            }

            return true;
        }

        // What the customer wrote while the AI was paused is still unanswered.
        // An empty turn stands down on its own.
        if ($node->type->isAiAgent()) {
            $this->scheduleAIAgentTurn($flowState, $node);
        }

        return true;
    }

    /**
     * Start a flow a person picked, from its start node, whatever was running.
     *
     * The conversation's one flow state is moved onto the chosen flow — the
     * same move a Go-to-flow node makes, and for the same reason (see
     * FlowLinkNodes). Variables collected so far go along; node bookkeeping of
     * the flow being left does not, which is also what makes any timer that
     * flow still had queued stand down when it fires.
     *
     * The caller has already put the conversation where a flow may run
     * (Pending, unassigned) and checked the flow belongs to the workspace.
     *
     * @return bool false when the flow has no start node to run from
     */
    public function triggerFlow(Conversation $conversation, Flow $flow): bool
    {
        if ($conversation->isGroup()) {
            return false;
        }

        $start = FlowNode::where('flow_id', $flow->id)->where('type', NodeType::Start)->first();

        if (! $start) {
            return false;
        }

        $this->clearAiHoldingMessage($conversation);
        AiTypingPresence::stop($conversation);
        FlowPresence::stop($conversation);

        // The new flow may never reach an AI node; one that does marks the
        // conversation again on its way in.
        $this->releaseAiHandling($conversation);

        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        $attributes = [
            'flow_id' => $flow->id,
            'current_node_id' => $start->id,
            'state_data' => FlowLinkNodes::carriedState($flowState?->state_data ?? [], true),
            'status' => FlowStateStatus::Running,
            'completed_at' => null,
        ];

        if ($flowState) {
            $flowState->update($attributes);
            $flowState->unsetRelation('currentNode');
            $flowState->unsetRelation('flow');
            $flowState->unsetRelation('conversation');
        } else {
            $flowState = FlowState::create(['conversation_id' => $conversation->id] + $attributes);
        }

        Log::info('FlowExecutor: Flow started by a person', [
            'conversation_id' => $conversation->id,
            'flow_id' => $flow->id,
            'flow_state_id' => $flowState->id,
        ]);

        $this->executeFromNode($flowState, $start);

        return true;
    }

    /** Whether somebody paused the flow while this request was holding it. */
    protected function pausedMeanwhile(FlowState $flowState): bool
    {
        return FlowState::whereKey($flowState->getKey())->value('status') === FlowStateStatus::Paused;
    }

    /**
     * Resolve the AIAgent node's service-hours behaviour (a 3-way mode):
     *   - always_ai           : AI always handles; handoff just moves to next node
     *   - handoff_in_hours    : AI handles, then hands a human the chat (in hours)
     *   - human_only_in_hours : within hours skip AI entirely → human; AI otherwise
     *
     * Falls back to the legacy `human_handoff_enabled` boolean for flows saved
     * before the mode field existed.
     */
    protected function handoffMode(array $data): string
    {
        $mode = $data['service_hours_behavior'] ?? null;

        if (in_array($mode, ['always_ai', 'handoff_in_hours', 'human_only_in_hours'], true)) {
            return $mode;
        }

        return ! empty($data['human_handoff_enabled']) ? 'handoff_in_hours' : 'always_ai';
    }

    /**
     * Route an AIAgent-node handoff. Unless the node is in `always_ai` mode, the
     * conversation is handed to the unassigned human queue — but only while the
     * connection has a person to give it to (HumanAvailabilityGate: its service
     * hours, or an agent online, whichever the connection chose). Otherwise fall
     * back to the flow's next node; for an AI-initiated request the AI keeps
     * handling and sends the away message.
     *
     * @param  bool  $aiCanContinue  true only for the hub's intentional handoff
     *                               request. Failure paths (no agent / error / max turns) cannot stay
     *                               with the AI and always fall through to the next node.
     */
    protected function routeHandoff(FlowState $flowState, FlowNode $node, string $reason, bool $aiCanContinue): void
    {
        if ($this->handoffMode($node->data ?? []) === 'always_ai') {
            // AI is done with this node; release it from the AI tab before advancing.
            $this->releaseAiHandling($flowState->conversation);
            $this->leaveAiNode($flowState, $node);

            return;
        }

        $connection = $flowState->conversation->connection;

        if (HumanAvailabilityGate::isAvailable($connection)) {
            $this->transferToHuman($flowState, $reason);

            return;
        }

        // Nobody to hand to: outside service hours, or nobody online — the
        // connection decides which of the two it is asking.
        if ($aiCanContinue) {
            $this->sendAwayMessageOnce($flowState, $connection);

            return; // stay on this AIAgent node, keep handling with the AI
        }

        // AI cannot continue and no human is available — advance the flow.
        $this->releaseAiHandling($flowState->conversation);
        $this->leaveAiNode($flowState, $node);
    }

    /**
     * Where an AI node goes when the AI is done with it.
     *
     * An AI Agent node has a single output, so it is simply the next node. The
     * AI-with-actions node has several — the payment outcomes among them — and
     * a handoff must take its own `handoff` output, never whichever edge
     * happens to be first: that could be `paid`, and the customer would be
     * thanked for a payment they never made.
     */
    protected function leaveAiNode(FlowState $flowState, FlowNode $node): void
    {
        if ($node->type === NodeType::AiTools) {
            $this->moveToNextNodeByBranch($flowState, $node, AiToolNodes::BRANCH_HANDOFF);

            return;
        }

        $this->moveToNextNode($flowState, $node);
    }

    /**
     * The hub asking for a person from outside a run.
     *
     * A proactive message (AiProactiveMessageService) is the agent speaking
     * after something happened elsewhere, and sometimes what it has to say ends
     * the AI's part: "your renewal is blocked, only the team can release it".
     * Without a way to hand over, the hub had to choose between sending a reply
     * that strands the customer and sending nothing — and it chose nothing, so
     * two verification returns never reached anybody.
     *
     * Deliberately the same door the run path uses, not a private shortcut: a
     * handoff asked for over the callback and one asked for inside a run are the
     * same event, so they route the same way. That means the node's
     * `service_hours_behavior` still decides — a flow set to `always_ai` moves
     * on instead of queueing, and when the connection has nobody to hand to
     * (outside its hours, or nobody online) the customer gets the away message
     * rather than a queue nobody is watching.
     *
     * `$aiCanContinue: true` for the same reason it is true in the run path:
     * this is the hub's intentional request, not a failure it cannot recover
     * from.
     */
    public function handoffRequestedByHub(FlowState $flowState, FlowNode $node, string $reason = 'ai_requested'): void
    {
        $this->routeHandoff($flowState, $node, $reason, aiCanContinue: true);
    }

    /**
     * Put the conversation in the "AI" tab: an AI Agent node is serving it.
     *
     * Only ever from Pending — never over Active (a person already took it) or
     * Resolved — and never for a group or an e-mail thread, which no AI serves.
     *
     * Written as a compare-and-set query rather than a model save, and both
     * halves of that matter. Through the model, ConversationObserver would leave
     * a "pending → ai_handling" note in every AI conversation and announce the
     * status to the chat widget — but the engine moving a thread between the
     * queue and the AI is bookkeeping, not an event anybody needs to read about.
     * And the `where status = pending` is what stops a stale copy of the
     * conversation from pulling back a thread an agent accepted a moment ago.
     *
     * The query still bumps `updated_at`, so a dashboard that was offline picks
     * the move up on its next sync; the broadcast moves the row between tabs for
     * everyone who is online.
     */
    protected function markAiHandling(Conversation $conversation): void
    {
        // From memory first, like releaseAiHandling(): every AI turn calls this,
        // and a conversation already in the AI tab should not cost a query.
        if ($conversation->status !== ConversationStatus::Pending) {
            return;
        }

        if ($conversation->isGroup() || $conversation->connection?->channel === Channel::Email) {
            return;
        }

        if (! $this->swapEngineStatus($conversation, ConversationStatus::Pending, ConversationStatus::AiHandling)) {
            return;
        }

        broadcast(new ConversationUpdated($conversation->fresh()));

        Log::info('FlowExecutor: Conversation now handled by AI', [
            'conversation_id' => $conversation->id,
        ]);
    }

    /**
     * The AI stopped serving — the flow moved past its node, or ended — and the
     * conversation still needs somebody: back to the Pending queue. No-op unless
     * it is AI-handling. Same compare-and-set as markAiHandling(), for the same
     * reasons.
     */
    protected function releaseAiHandling(Conversation $conversation): void
    {
        // Read from memory first: most callers hold a conversation that is not
        // AI-handling at all, and should not pay a query to learn it.
        if ($conversation->status !== ConversationStatus::AiHandling) {
            return;
        }

        if (! $this->swapEngineStatus($conversation, ConversationStatus::AiHandling, ConversationStatus::Pending)) {
            return;
        }

        broadcast(new ConversationUpdated($conversation->fresh()));

        Log::info('FlowExecutor: AI released conversation back to Pending', [
            'conversation_id' => $conversation->id,
        ]);
    }

    /**
     * Move the conversation between the two statuses the engine owns, only if it
     * is still in the first one, and bring the in-memory model along.
     *
     * @return bool whether this call made the change
     */
    protected function swapEngineStatus(Conversation $conversation, ConversationStatus $from, ConversationStatus $to): bool
    {
        $changed = Conversation::whereKey($conversation->getKey())
            ->where('status', $from->value)
            ->update(['status' => $to->value]);

        if ($changed === 0) {
            return false;
        }

        $conversation->status = $to;
        $conversation->syncOriginalAttribute('status');

        return true;
    }

    /**
     * Whether the conversation is still in a status the flow runs in, read from
     * the database rather than from the copy this request has been holding.
     */
    protected function stillWithTheFlow(Conversation $conversation): bool
    {
        // Through the model query, so the value comes back already cast.
        $status = Conversation::whereKey($conversation->getKey())->value('status');

        return $status instanceof ConversationStatus
            && in_array($status, ConversationStatus::flowEligible(), true);
    }

    /**
     * Hand the conversation to a human: flag it, drop it back into the
     * unassigned Pending queue, stop the AI, and notify every agent in realtime.
     */
    protected function transferToHuman(FlowState $flowState, string $reason): void
    {
        $conversation = $flowState->conversation;

        // A compare-and-set, like the AI's own moves. An agent can press
        // "Assumir da IA" while the model is still thinking, and a handoff that
        // lands after that must not undo it — without the `where` it would wipe
        // the agent off the thread and drop it back into the queue under them.
        // It also keeps the move out of ai_handling from writing a status note:
        // the badge, the toast and the live board already say a person is
        // needed, and a note would say it a fourth time.
        $changed = Conversation::whereKey($conversation->getKey())
            ->whereIn('status', array_map(
                fn (ConversationStatus $status) => $status->value,
                ConversationStatus::flowEligible(),
            ))
            ->update([
                'needs_human' => true,
                'handoff_reason' => $reason,
                'handoff_at' => now(),
                'user_id' => null,                 // unassigned — any agent can pick it up
                'status' => ConversationStatus::Pending->value,
            ]);

        if ($changed === 0) {
            Log::info('FlowExecutor: Handoff skipped, the conversation already left the flow', [
                'conversation_id' => $conversation->id,
                'reason' => $reason,
            ]);

            return;
        }

        $conversation->refresh();

        // Stop the AI so it no longer auto-replies; flow state is preserved.
        $this->stopFlow($conversation);

        $fresh = $conversation->fresh();

        broadcast(new ConversationHandoff($fresh, $reason));
        broadcast(new ConversationUpdated($fresh));

        Log::info('FlowExecutor: Conversation handed off to human queue', [
            'conversation_id' => $conversation->id,
            'reason' => $reason,
        ]);
    }

    /**
     * Send the connection's configured away message at most once per flow run.
     */
    protected function sendAwayMessageOnce(FlowState $flowState, Connection $connection): void
    {
        $stateData = $flowState->state_data ?? [];

        if (! empty($stateData['_away_message_sent'])) {
            return;
        }

        $awayMessage = BusinessHours::awayMessage($connection);

        if ($awayMessage) {
            $awayMessage = $this->interpolateVariables($awayMessage, $flowState);

            try {
                $message = $this->messageService->sendMessage($flowState->conversation, [
                    'message' => $awayMessage,
                ]);

                if ($message) {
                    $message->update(['sent_by_flow_id' => $flowState->flow_id]);
                    broadcast(new MessageReceived($message));
                }
            } catch (\Throwable $th) {
                // Not marked as sent: the customer has not been told yet, and
                // whatever comes after this must still run.
                Log::error('FlowExecutor: Failed to send the away message', [
                    'conversation_id' => $flowState->conversation_id,
                    'error' => $th->getMessage(),
                ]);

                return;
            }
        }

        $stateData['_away_message_sent'] = true;
        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * Resume a flow after receiving user input
     */
    public function resumeFlow(Conversation $conversation, string $userInput): void
    {
        // Automation flows are 1:1 only — never run in group conversations.
        if ($conversation->isGroup()) {
            return;
        }

        // Only resume flow for flow-eligible conversations (Pending queue or active AI turn)
        if (! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            Log::info('FlowExecutor: Cannot resume flow, conversation is not flow-eligible', [
                'conversation_id' => $conversation->id,
                'status' => $conversation->status->value,
            ]);

            // Stop any active flow
            $this->stopFlow($conversation);

            return;
        }

        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        // The customer just wrote, and on each of the dead ends below nothing
        // is going to answer them. A conversation still shown as AI-handling
        // there — its flow was deleted, or the node it sat on — goes back to
        // the queue, where a person will see it. No-op for everything else.
        if (! $flowState) {
            $this->releaseAiHandling($conversation);

            return; // No active flow
        }

        // Don't resume flows that are already completed, stopped, or failed
        if ($flowState->status !== FlowStateStatus::Running) {
            Log::info('FlowExecutor: Cannot resume flow, flow is not running', [
                'conversation_id' => $conversation->id,
                'flow_state_id' => $flowState->id,
                'status' => $flowState->status->value,
            ]);

            $this->releaseAiHandling($conversation);

            return;
        }

        // The customer wrote, so whatever chain of go-to-flow jumps led here
        // was a conversation, not a loop. The counter only guards jumps made
        // with nobody on the other end.
        if (! empty(($flowState->state_data ?? [])[FlowLinkNodes::JUMPS_KEY])) {
            $stateData = $flowState->state_data;
            $stateData[FlowLinkNodes::JUMPS_KEY] = 0;
            $flowState->update(['state_data' => $stateData]);
        }

        $currentNode = $flowState->currentNode;
        $this->localize($flowState, $currentNode);

        if (! $currentNode) {
            Log::error('FlowExecutor: Current node not found (flow state preserved)', [
                'flow_state_id' => $flowState->id,
            ]);

            $this->releaseAiHandling($conversation);

            // Don't delete flow state - preserve for debugging
            return;
        }

        Log::info('FlowExecutor: Resuming flow from user input', [
            'conversation_id' => $conversation->id,
            'current_node_id' => $currentNode->id,
            'current_node_type' => $currentNode->type->value,
            'user_input' => substr($userInput, 0, 50), // Log first 50 chars only
        ]);

        // Special handling for AIAgent nodes - feed user input to the agent.
        //
        // $userInput is deliberately not forwarded: the turn is assembled from
        // the stored messages instead. A caption reaches the agent as a string
        // either way, but only the row it was stored on knows there is an
        // image underneath it — and only the stored watermark can tell that
        // something arrived while an earlier turn was held back.
        //
        // Nor is the turn run here. It is armed, and this message re-arms it —
        // see scheduleAIAgentTurn(). Answering each message as it lands is what
        // made a customer typing in bursts get one reply per burst.
        if ($currentNode->type->isAiAgent()) {
            $this->scheduleAIAgentTurn($flowState, $currentNode);

            return;
        }

        // Past this point the message is not the AI's to answer. The AI node
        // always releases the conversation on its way out, so this only ever
        // mends a state that should not exist — cheaply: it reads the status
        // it already holds before touching the database.
        $this->releaseAiHandling($conversation);

        // Special handling for Response nodes - validate and store input
        if ($currentNode->type === NodeType::Response) {
            // Check if this Response node has sent its prompt yet
            $stateData = $flowState->state_data ?? [];
            $promptSentFlag = "_response_sent_{$currentNode->id}";

            if (! isset($stateData[$promptSentFlag])) {
                // Prompt hasn't been sent yet - execute Response node first (send prompt)
                Log::info('FlowExecutor: Response node reached but prompt not sent yet, executing Response node', [
                    'node_id' => $currentNode->id,
                    'conversation_id' => $conversation->id,
                ]);

                $this->executeResponseNode($flowState, $currentNode);

                return;
            }

            // Prompt already sent - handle user input
            $this->handleResponseNodeInput($flowState, $currentNode, $userInput);

            return;
        }

        // Wait for reply: a node the flow reached without running (a
        // conversation moved here by the migration, say) runs first; a parked
        // one takes this message as the reply, or into its burst window.
        if ($currentNode->type === NodeType::WaitResponse) {
            if (! array_key_exists(WaitResponseNodes::parkedKey($currentNode->id), $flowState->state_data ?? [])) {
                $this->executeWaitResponseNode($flowState, $currentNode);

                return;
            }

            $this->receiveWaitResponseInput($flowState, $currentNode, $userInput);

            return;
        }

        // An AI media node waits for the model, not for the customer: what they
        // write meanwhile does not move the flow, and running the node again
        // would pay for a second file.
        if ($currentNode->type === NodeType::AiMedia) {
            if (! array_key_exists(AiMediaNodes::stateKey($currentNode->id), $flowState->state_data ?? [])) {
                $this->executeAiMediaNode($flowState, $currentNode);
            }

            return;
        }

        // A receipt node waits for a file. One that was reached without running
        // runs first; a parked one looks at what just arrived.
        if ($currentNode->type === NodeType::Receipt) {
            if (! array_key_exists(ReceiptNodes::stateKey($currentNode->id), $flowState->state_data ?? [])) {
                $this->executeReceiptNode($flowState, $currentNode);

                return;
            }

            $this->receiveReceiptInput($flowState, $currentNode);

            return;
        }

        // A payment node waits for the gateway, not for the customer. Writing
        // "já paguei" does not move it — the webhook, the expiry job or the
        // sweep does, through resumeFromPayment(). Re-running the node here
        // would issue a second charge for the same step.
        if ($currentNode->type === NodeType::Payment && $this->pendingPaymentId($flowState, $currentNode) !== null) {
            Log::info('FlowExecutor: Customer wrote while a payment is pending, still waiting on the gateway', [
                'conversation_id' => $conversation->id,
                'node_id' => $currentNode->id,
            ]);

            return;
        }

        // An interval waits for the clock, not for the customer. Writing "?"
        // into it moves nothing — and re-running the node here would restart
        // the wait, so somebody who wrote twice would never reach the end of
        // it. This is the one behaviour that keeps it distinct from Wait for
        // reply, which is the node an author wants when the customer *should*
        // be able to end the wait.
        if ($currentNode->type === NodeType::Interval && $this->intervalToken($flowState, $currentNode->id) !== null) {
            Log::info('FlowExecutor: Customer wrote during an interval, still waiting on the clock', [
                'conversation_id' => $conversation->id,
                'node_id' => $currentNode->id,
            ]);

            return;
        }

        // A call is the same: the end of the call moves it. Re-running the node
        // here would ring the customer a second time — and somebody who writes
        // "alô?" while it rings is answering the call, not the flow.
        if ($currentNode->type === NodeType::Call && $this->callToken($flowState, $currentNode->id) !== null) {
            Log::info('FlowExecutor: Customer wrote during a call, still waiting on it', [
                'conversation_id' => $conversation->id,
                'node_id' => $currentNode->id,
            ]);

            return;
        }

        // The same for an invoice node: the authority moves it, and running it
        // again would ask for a second fiscal document for the same sale.
        if ($currentNode->type === NodeType::Invoice && $this->pendingInvoiceId($flowState, $currentNode) !== null) {
            Log::info('FlowExecutor: Customer wrote while an invoice is being authorized, still waiting', [
                'conversation_id' => $conversation->id,
                'node_id' => $currentNode->id,
            ]);

            return;
        }

        // Interactive nodes wait the same way: send once, then treat the next
        // inbound message as the customer's pick.
        if ($currentNode->type === NodeType::Interactive) {
            $stateData = $flowState->state_data ?? [];

            if (! isset($stateData["_interactive_sent_{$currentNode->id}"])) {
                $this->executeInteractiveNode($flowState, $currentNode);

                return;
            }

            $this->handleInteractiveNodeInput($flowState, $currentNode, $userInput);

            return;
        }

        // For other node types, execute the current node
        $this->executeFromNode($flowState, $currentNode);
    }

    /**
     * Handle user input for Response node - validate, store, and move to next
     */
    protected function handleResponseNodeInput(FlowState $flowState, FlowNode $node, string $userInput): void
    {
        $data = $node->data;
        $conversation = $flowState->conversation;
        $variableKey = $data['variable_key'] ?? null;
        // Legacy nodes saved the key as "variable.x" — templates and Condition
        // lookups resolve {{variable.x}} to state_data['x'], so store bare.
        if (is_string($variableKey)) {
            $variableKey = preg_replace('/^(?:variable\.)+/', '', $variableKey) ?: null;
        }
        $validationType = $data['validation'] ?? 'any';
        $errorMessage = $this->interpolateVariables(
            (string) ($data['error_message'] ?? 'Input tidak valid. Silakan coba lagi.'),
            $flowState
        );

        Log::info('FlowExecutor: Processing Response node input', [
            'node_id' => $node->id,
            'variable_key' => $variableKey,
            'validation_type' => $validationType,
            'input_length' => strlen($userInput),
        ]);

        // Validate input
        $isValid = $this->validateInput($userInput, $validationType);

        if (! $isValid) {
            // Send error message and ask again (don't move to next node)
            Log::warning('FlowExecutor: Response validation failed', [
                'node_id' => $node->id,
                'validation_type' => $validationType,
                'input' => substr($userInput, 0, 50),
            ]);

            try {
                $errorMessageData = [
                    'message' => $errorMessage,
                ];

                $message = $this->messageService->sendMessage($conversation, $errorMessageData);

                if ($message) {
                    $message->update(['sent_by_flow_id' => $flowState->flow_id]);
                    broadcast(new MessageReceived($message));
                }
            } catch (\Throwable $th) {
                Log::error('FlowExecutor: Failed to send validation error message', [
                    'error' => $th->getMessage(),
                ]);
            }

            // Stay on current Response node - don't move.
            return;
        }

        // Valid input - store in state_data and clear the flag
        $stateData = $flowState->state_data ?? [];

        if ($variableKey) {
            $stateData[$variableKey] = $userInput;

            Log::info('FlowExecutor: Response input stored in state_data', [
                'node_id' => $node->id,
                'variable_key' => $variableKey,
                'value' => substr($userInput, 0, 50),
            ]);
        }

        // Clear the response sent flag since we're moving to next node
        unset($stateData["_response_sent_{$node->id}"]);

        $flowState->update([
            'state_data' => $stateData,
        ]);

        // Move to next node and execute it
        $this->moveToNextNode($flowState, $node);
    }

    /**
     * Execute a Wait for reply node — send its message, if it has one, and park.
     *
     * Nothing moves the flow on from here but the customer (resumeFlow), the
     * node's own limit (runWaitResponseTimeout) or a burst window closing
     * (runWaitResponseBuffer).
     */
    protected function executeWaitResponseNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $text = WaitResponseNodes::message($data);

        if (trim($text) !== '') {
            try {
                $message = $this->sendByMessageType($conversation, ['message_type' => 'text', 'body' => $text], $flowState);
            } catch (\Throwable $th) {
                $message = null;

                Log::error('FlowExecutor: Error sending the wait-for-reply message', [
                    'node_id' => $node->id,
                    'error' => $th->getMessage(),
                ]);
            }

            if (! $message) {
                // Not parked, the way a Response node whose question failed is
                // not: the customer never saw what they are meant to answer, so
                // their next message runs this node again instead of being
                // taken as the answer to it.
                Log::error('FlowExecutor: Failed to send the wait-for-reply message', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                ]);

                return;
            }

            broadcast(new MessageReceived($message));
        }

        $this->parkWaitResponse($flowState, $node);
    }

    /**
     * Start (or restart) waiting on this node.
     *
     * The watermark is the newest message in the conversation right now. It is
     * what keeps the message that *led* here — the customer's "oi" that started
     * the flow — from being read back as the reply, and after a failed format
     * check it is what lets the next attempt be read on its own.
     */
    protected function parkWaitResponse(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;

        $stateData = $flowState->state_data ?? [];
        $stateData[WaitResponseNodes::parkedKey($node->id)] = (int) Message::where('conversation_id', $conversation->id)->max('id');
        unset($stateData[WaitResponseNodes::bufferKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        $this->armWaitResponseTimeout($flowState, $node);

        // The one phase that can last days, so it names what the flow is
        // holding out for and, when there is a limit, how long is left on it.
        LiveActivity::flowAwaiting(
            $conversation,
            $node,
            WaitResponseNodes::timeoutSeconds($data),
            ['variable_key' => WaitResponseNodes::variableKey($data)],
        );

        Log::info('FlowExecutor: Waiting for the customer to reply', [
            'node_id' => $node->id,
            'conversation_id' => $conversation->id,
        ]);
    }

    /**
     * The customer wrote while the node was parked.
     *
     * With no buffer the message is the reply. With one it opens — or pushes
     * back — a window, and the reply is everything that arrived by the time the
     * window closes: the AI node's debounce, for the AI node's reason. People do
     * not write one message per thought.
     */
    protected function receiveWaitResponseInput(FlowState $flowState, FlowNode $node, string $userInput): void
    {
        $data = $node->data ?? [];
        $stateData = $flowState->state_data ?? [];

        // The customer is here, so the silence the clock was timing never
        // happened. Dropping the token is enough: the queued job finds none and
        // steps aside.
        unset($stateData[WaitResponseNodes::timeoutKey($node->id)]);

        $seconds = WaitResponseNodes::bufferSeconds($data);

        if ($seconds <= 0) {
            $flowState->update(['state_data' => $stateData]);
            $this->handleWaitResponseInput($flowState, $node, $userInput);

            return;
        }

        $token = (string) Str::uuid();
        $stateData[WaitResponseNodes::bufferKey($node->id)] = $token;
        $flowState->update(['state_data' => $stateData]);

        RunFlowWaitResponseBuffer::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addSeconds($seconds));

        LiveActivity::flowAwaiting($flowState->conversation, $node, $seconds, [
            'variable_key' => WaitResponseNodes::variableKey($data),
            'buffering' => true,
        ]);
    }

    /**
     * The burst window closed — read everything the customer sent as one reply.
     *
     * Called by RunFlowWaitResponseBuffer. A job whose token was replaced by a
     * later message steps aside; only the newest one reads.
     */
    public function runWaitResponseBuffer(int $flowStateId, int $nodeId, string $token): void
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || ($flowState->state_data[WaitResponseNodes::bufferKey($nodeId)] ?? null) !== $token) {
            return;
        }

        $node = $this->parkedWaitResponseNode($flowState, $nodeId);

        if (! $node) {
            return;
        }

        $stateData = $flowState->state_data ?? [];
        $watermark = (int) ($stateData[WaitResponseNodes::parkedKey($nodeId)] ?? 0);
        unset($stateData[WaitResponseNodes::bufferKey($nodeId)]);
        $flowState->update(['state_data' => $stateData]);

        $reply = Message::query()
            ->where('conversation_id', $flowState->conversation_id)
            ->where('id', '>', $watermark)
            ->where('sender_type', SenderType::Incoming)
            ->where('message_type', '!=', MessageType::Info)
            ->exceptExternalAutomation()
            ->exceptIncidentHandled()
            ->orderBy('id')
            ->pluck('body')
            ->map(fn ($body) => trim((string) $body))
            ->filter(fn (string $body) => $body !== '')
            ->implode("\n");

        $this->handleWaitResponseInput($flowState, $node, $reply);
    }

    /**
     * A complete reply: check its format, store it, take `replied`.
     */
    protected function handleWaitResponseInput(FlowState $flowState, FlowNode $node, string $reply): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $reply = trim($reply);
        $validation = WaitResponseNodes::validation($data);

        if ($validation !== null && ! $this->validateInput($reply, $validation)) {
            Log::info('FlowExecutor: Wait-for-reply answer failed validation', [
                'node_id' => $node->id,
                'validation' => $validation,
            ]);

            $error = trim($this->interpolateVariables((string) ($data['error_message'] ?? ''), $flowState));

            if ($error !== '') {
                try {
                    $message = $this->messageService->sendMessage($conversation, ['message' => $error]);

                    if ($message) {
                        $message->update(['sent_by_flow_id' => $flowState->flow_id]);
                        broadcast(new MessageReceived($message));
                    }
                } catch (\Throwable $th) {
                    Log::error('FlowExecutor: Failed to send the wait-for-reply error message', [
                        'node_id' => $node->id,
                        'error' => $th->getMessage(),
                    ]);
                }
            }

            // Still here, still answering — wrongly. Wait again from now: the
            // next attempt is read on its own and the clock starts over.
            $this->parkWaitResponse($flowState, $node);

            return;
        }

        $stateData = $flowState->state_data ?? [];
        $variableKey = WaitResponseNodes::variableKey($data);

        if ($variableKey !== null) {
            $stateData[$variableKey] = $reply;
        }

        unset(
            $stateData[WaitResponseNodes::parkedKey($node->id)],
            $stateData[WaitResponseNodes::timeoutKey($node->id)],
            $stateData[WaitResponseNodes::bufferKey($node->id)],
        );

        $flowState->update(['state_data' => $stateData]);

        // Edges written with no value by an importer or by hand still mean the
        // node's ordinary way out.
        $edge = $node->outgoingEdges()->where('condition_value', WaitResponseNodes::BRANCH_REPLIED)->first()
            ?? $node->outgoingEdges()->whereNull('condition_value')->first();

        if (! $edge) {
            // Left running here, the next message would be read as another
            // reply to a wait that already ended.
            Log::info('FlowExecutor: Flow completed after the customer replied', [
                'node_id' => $node->id,
                'flow_state_id' => $flowState->id,
            ]);

            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->followEdge($flowState, $edge, ['branch' => WaitResponseNodes::BRANCH_REPLIED]);
    }

    /**
     * Arm (or re-arm) the node's limit, or clear a stale one when it has none.
     *
     * A fresh token each time, so a job queued for an earlier arming finds a
     * stranger's token and steps aside — the same debounce the AI turn uses,
     * and for the same reason: the queue holds jobs the flow has moved past.
     */
    protected function armWaitResponseTimeout(FlowState $flowState, FlowNode $node): void
    {
        $seconds = WaitResponseNodes::timeoutSeconds($node->data ?? []);
        $stateData = $flowState->state_data ?? [];
        $key = WaitResponseNodes::timeoutKey($node->id);

        if ($seconds <= 0) {
            if (array_key_exists($key, $stateData)) {
                unset($stateData[$key]);
                $flowState->update(['state_data' => $stateData]);
            }

            return;
        }

        $token = (string) Str::uuid();
        $stateData[$key] = $token;
        $flowState->update(['state_data' => $stateData]);

        RunFlowWaitResponseTimeout::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addSeconds($seconds));
    }

    /**
     * The node, when the flow is still parked on it in a conversation the flow
     * may still speak in — or null for a job the conversation has moved past.
     */
    protected function parkedWaitResponseNode(FlowState $flowState, int $nodeId): ?FlowNode
    {
        if ($flowState->status !== FlowStateStatus::Running || $flowState->current_node_id !== $nodeId) {
            return null;
        }

        $node = FlowNode::find($nodeId);

        if (! $node || $node->type !== NodeType::WaitResponse) {
            return null;
        }

        $this->localize($flowState, $node);

        $conversation = $flowState->conversation;

        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            // An agent took the conversation while the node waited. Whatever the
            // author wanted to happen next, it was not this.
            return null;
        }

        return $node;
    }

    /**
     * Nobody answered in time — take the Wait for reply node's `timeout` branch.
     *
     * Called by RunFlowWaitResponseTimeout. An unwired timeout branch is not a
     * failure: the node goes on waiting, which is why the edge is looked up
     * before any state is touched.
     */
    public function runWaitResponseTimeout(int $flowStateId, int $nodeId, string $token): void
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || ($flowState->state_data[WaitResponseNodes::timeoutKey($nodeId)] ?? null) !== $token) {
            return;
        }

        $node = $this->parkedWaitResponseNode($flowState, $nodeId);

        if (! $node) {
            return;
        }

        $edge = $node->outgoingEdges()
            ->where('condition_value', WaitResponseNodes::BRANCH_TIMEOUT)
            ->first();

        if (! $edge) {
            Log::info('FlowExecutor: Wait-for-reply limit ran out with no branch wired, still waiting', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
            ]);

            return;
        }

        $stateData = $flowState->state_data ?? [];
        unset(
            $stateData[WaitResponseNodes::parkedKey($nodeId)],
            $stateData[WaitResponseNodes::timeoutKey($nodeId)],
            $stateData[WaitResponseNodes::bufferKey($nodeId)],
        );
        $flowState->update(['state_data' => $stateData]);

        Log::info('FlowExecutor: No reply in time, taking the timeout branch', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
        ]);

        $this->followEdge($flowState, $edge, ['branch' => WaitResponseNodes::BRANCH_TIMEOUT]);
    }

    /**
     * Execute an AIAgent node.
     *
     * The first turn always greets with the configured `welcoming_message`.
     * Whether the AI also runs on that first turn depends on what the customer
     * opened with, and AiFirstMessage is what decides: a bare "Halo" gets the
     * welcome and nothing else, because a model handed a greeting and no context
     * answers it awkwardly — but somebody who opens with their actual problem
     * gets both, because making them repeat themselves is the platform asking
     * for something it was already given.
     *
     * In that second case the welcome is held back and sent immediately before
     * the AI's answer (handleAIAgentInput). Sent up front, it landed on its own
     * and was followed by the grouping window plus the model's seconds of
     * silence — and a customer reading "Oi! Como posso ajudar?" right under the
     * question they had just asked could not tell whether anybody had read it.
     * Every later turn goes to the AI.
     *
     * If no fresh incoming message exists, the node simply waits — the
     * next user reply will be routed here via resumeFlow().
     */
    protected function executeAIAgentNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];

        // Mode "AI only outside service hours": within service hours this node
        // must not run the AI at all — hand straight to the human queue and stop.
        if ($this->handoffMode($data) === 'human_only_in_hours'
            && BusinessHours::isOpen($flowState->conversation->connection)) {
            Log::info('FlowExecutor: AIAgent skipped — within service hours, routing to human', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
            ]);
            $this->transferToHuman($flowState, 'service_hours');

            return;
        }

        // A node nobody finished configuring. The save endpoint accepts one —
        // a single half-built step must not stop the rest of the flow from
        // being saved — so this is where it is made safe: with no agent to
        // talk to, the node does what it does when an agent hands off (the
        // next node, or the human queue in the handoff modes). Checked before
        // the welcome, because greeting the customer on behalf of an AI that
        // will never answer is a promise the flow cannot keep, and before the
        // conversation is moved to the AI tab it would leave straight away.
        if (empty($data['ai_hub_agent_id'])) {
            Log::warning('FlowExecutor: AIAgent node has no agent configured, handing off', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
            ]);

            $stateData = $flowState->state_data ?? [];
            $stateData["_ai_handoff_reason_{$node->id}"] = 'agent_missing';
            $flowState->update(['state_data' => $stateData]);

            $this->routeHandoff($flowState, $node, 'agent_missing', false);

            return;
        }

        // From here the AI owns the conversation — surface it in the "AI" tab.
        $this->markAiHandling($flowState->conversation);

        $stateData = $flowState->state_data ?? [];
        $turnsKey = "_ai_turns_{$node->id}";
        $lastProcessedKey = "_ai_last_processed_message_id_{$node->id}";

        if (! isset($stateData[$turnsKey])) {
            $stateData[$turnsKey] = 0;
            $flowState->update(['state_data' => $stateData]);
        }

        $isFirstTurn = ($stateData[$turnsKey] ?? 0) === 0;

        // On entry, what the customer said before the last message anybody
        // sent them was already dealt with — a Response node took it, a Message
        // node answered it. It reaches the agent as context, not as a question
        // still owed an answer (see AiConversationContext).
        $lastProcessedId = array_key_exists($lastProcessedKey, $stateData)
            ? (int) $stateData[$lastProcessedKey]
            : AiConversationContext::answeredUpTo($flowState->conversation_id);

        // The whole burst, not just its first line. "oi" and the question that
        // follows it a second later are one opening, and reading only the
        // earlier of the two is how a real question gets filed as a greeting.
        $pendingMessages = $this->pendingAiMessages($flowState, $lastProcessedId);

        if ($pendingMessages->isEmpty() && $isFirstTurn && $lastProcessedId > 0) {
            // Reached straight after the flow spoke, with nothing from the
            // customer still unanswered: greet and wait for their reply, which
            // the agent then reads alongside everything the flow told them.
            $welcomingMessage = trim((string) ($data['welcoming_message'] ?? ''));

            if ($welcomingMessage !== '') {
                $this->sendAIAgentWelcome($flowState, $node, $welcomingMessage, $lastProcessedId);
            } else {
                $stateData[$turnsKey] = 1;
                $stateData[$lastProcessedKey] = $lastProcessedId;
                $flowState->update(['state_data' => $stateData]);
            }

            return;
        }

        if ($pendingMessages->isEmpty()) {
            Log::info('FlowExecutor: AIAgent node reached, no pending input — waiting', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'turns' => $stateData[$turnsKey],
            ]);

            return;
        }

        $newestPendingId = (int) $pendingMessages->last()->id;

        if ($isFirstTurn) {
            $welcomingMessage = trim((string) ($data['welcoming_message'] ?? ''));

            if ($welcomingMessage === '') {
                // No greeting to send, so nothing stands in for an answer: the
                // AI takes the opening itself, whatever it says. This used to
                // skip the first turn and answer the next message instead,
                // which left a customer who wrote "oi" talking to silence until
                // they wrote again. The entry watermark, not the newest id, is
                // what puts the opening into the turn — the value the welcome
                // path writes when it lets the AI answer (pendingAiMessages()).
                Log::info('FlowExecutor: AIAgent node has no welcoming message, the AI answers the opening', [
                    'node_id' => $node->id,
                    'conversation_id' => $flowState->conversation_id,
                ]);

                $stateData[$turnsKey] = 1;
                $stateData[$lastProcessedKey] = $lastProcessedId;
                $flowState->update(['state_data' => $stateData]);

                $this->scheduleAIAgentTurn($flowState, $node);

                return;
            }

            // Off means the node keeps the older behaviour: greet, then wait
            // for the customer to say something a second time. Absent means
            // on — the flows built before this existed are the ones the
            // dropped question was costing.
            $answerNow = ($data['answer_first_message'] ?? true)
                && AiFirstMessage::needsAnswer($pendingMessages);

            Log::info('FlowExecutor: AIAgent first turn', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'message_ids' => $pendingMessages->pluck('id')->all(),
                'answering_now' => $answerNow,
            ]);

            // The entry watermark when the AI is about to answer: leaving these
            // messages unprocessed is exactly what puts them in the turn. The
            // welcome itself then waits for that answer (see the docblock).
            $this->sendAIAgentWelcome(
                $flowState,
                $node,
                $welcomingMessage,
                $answerNow ? $lastProcessedId : $newestPendingId,
                holdForAnswer: $answerNow,
            );

            if ($answerNow) {
                // Armed rather than run, so the customer still gets the
                // grouping window they would get on any other turn — the
                // opening burst is the one most likely to still be arriving.
                $this->scheduleAIAgentTurn($flowState, $node);
            }

            return;
        }

        Log::info('FlowExecutor: AIAgent processing pending message on node entry', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'message_id' => $newestPendingId,
        ]);

        $this->scheduleAIAgentTurn($flowState, $node);
    }

    /**
     * Arm the AI turn for this node, or push back the one already armed.
     *
     * This is the whole of the burst handling: the token written here is what
     * the queued job checks itself against when it wakes up, so the only job
     * that gets to run is the one armed by the last message the customer sent.
     * Everything queued behind an earlier message finds a token that is no
     * longer its own and steps aside — and the turn that does run assembles
     * every message since the watermark, so nothing is lost by waiting.
     */
    protected function scheduleAIAgentTurn(FlowState $flowState, FlowNode $node): void
    {
        $delay = $this->aiTurnDelaySeconds($node);
        $token = (string) Str::uuid();

        $stateData = $flowState->state_data ?? [];
        $stateData[$this->aiDebounceKey($node->id)] = $token;
        // The customer wrote, so whatever follow-up was waiting on their
        // silence is over. The turn this arms re-arms a fresh chain from the
        // first step once it has answered.
        unset($stateData[$this->aiFollowUpKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        RunAiAgentTurn::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addSeconds($delay));

        // The debounce window is silence with a reason, and it is the silence
        // agents misread most often: nothing has been sent, nothing is being
        // computed, the bot is simply letting the customer finish. Saying so
        // is what stops somebody taking the thread over mid-turn.
        LiveActivity::aiArmed($flowState->conversation, $node, $delay);

        // The agent is told; the customer is not, and they are the one staring
        // at a conversation that has stopped. "digitando…" starts here rather
        // than at the hub call because this window is the first half of the
        // wait — and on a node that sets a long one, most of it.
        AiTypingPresence::start($flowState->conversation);

        Log::info('FlowExecutor: AIAgent turn armed', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'delay_seconds' => $delay,
        ]);
    }

    /**
     * Run a turn that was armed earlier, if it is still the one owed.
     *
     * Returns false — and only false — when another turn holds this
     * conversation, which is the caller's cue to come back rather than give
     * up: the messages this one was armed for are still unanswered.
     */
    public function runScheduledAiTurn(int $flowStateId, int $nodeId, string $token): bool
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || $flowState->status !== FlowStateStatus::Running) {
            return true;
        }

        // A later message re-armed the turn. That job owns it now.
        if (($flowState->state_data[$this->aiDebounceKey($nodeId)] ?? null) !== $token) {
            return true;
        }

        $node = $flowState->currentNode;

        if (! $node || $node->id !== $nodeId || ! $node->type->isAiAgent()) {
            return true;
        }

        $this->localize($flowState, $node);

        $conversation = $flowState->conversation;

        // Between the arming and now, an agent may have taken the conversation.
        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return true;
        }

        $lock = Cache::lock($this->aiTurnLockKey($conversation->id), self::AI_TURN_LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            // The turn we queued behind may have moved the watermark, sent the
            // reply, or handed the conversation to a human while we waited.
            $flowState->refresh();

            $stateData = $flowState->state_data ?? [];

            if ($flowState->status !== FlowStateStatus::Running
                || $flowState->current_node_id !== $nodeId
                || ($stateData[$this->aiDebounceKey($nodeId)] ?? null) !== $token) {
                return true;
            }

            // Disarmed before the turn runs, not after: from here on, anything
            // that arrives is the next turn's input, and resumeAfterMedia reads
            // this key to tell "a turn is coming" from "a turn is waiting on me".
            unset($stateData[$this->aiDebounceKey($nodeId)]);
            $flowState->update(['state_data' => $stateData]);

            $this->runAIAgentTurn($flowState, $node);
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * How long this node waits for the customer to finish typing.
     *
     * The node's own setting wins; the config default covers every flow built
     * before the field existed. Clamped, because the value comes from a form.
     */
    protected function aiTurnDelaySeconds(FlowNode $node): int
    {
        $configured = ($node->data ?? [])['response_delay_seconds'] ?? null;

        $seconds = is_numeric($configured)
            ? (int) $configured
            : (int) config('ai.turn_delay_seconds', 8);

        return max(0, min($seconds, (int) config('ai.max_turn_delay_seconds', 300)));
    }

    protected function aiDebounceKey(int $nodeId): string
    {
        return "_ai_debounce_token_{$nodeId}";
    }

    protected function aiTurnLockKey(int $conversationId): string
    {
        return "ai-turn:{$conversationId}";
    }

    /** Where the pending "um momento…" for this conversation is claimed. */
    protected function aiHoldingKey(int $conversationId): string
    {
        return "ai-holding:{$conversationId}";
    }

    /**
     * Arm the holding message, if this node has one and nothing has armed one
     * already for this wait.
     *
     * The delay is measured from the customer's last message, not from now:
     * what they experience is one silence, and by the time a turn actually runs
     * most of the configured threshold has usually been spent in the debounce
     * window. A node that waits 30s for the burst to finish would otherwise
     * tell the customer to hold on 38 seconds in, long after they stopped
     * wondering whether anyone had read it.
     *
     * `Cache::add` is what keeps it to one line per wait: a turn deferred for a
     * download arms it, and the turn that resumes afterwards finds the claim
     * already taken rather than promising the same thing twice.
     *
     * @param  Collection<int, Message>  $messages  the turn's input, oldest first
     */
    protected function scheduleAiHoldingMessage(FlowState $flowState, FlowNode $node, Collection $messages, bool $media): void
    {
        $config = AiHoldingMessage::config($node->data ?? []);

        if (! $config['enabled'] || $messages->isEmpty()) {
            return;
        }

        $last = $messages->last();
        $token = (string) Str::uuid();

        $elapsed = (int) ($last->created_at?->diffInSeconds(now(), absolute: true) ?? 0);
        $delay = max(0, $config['after_seconds'] - $elapsed);

        // Long enough to outlive the wait it covers: the job re-reads this
        // token, and one that expired underneath it would simply be a courtesy
        // that never arrives.
        if (! Cache::add($this->aiHoldingKey($flowState->conversation_id), $token, $delay + self::AI_TURN_LOCK_SECONDS)) {
            return;
        }

        // ⚠️ Decided here, before the hub call, and sent **in this worker** —
        // never as a job, whenever the wait is going to cross the threshold.
        //
        // This method runs inside RunAiAgentTurn, on the `default` queue, and
        // the very next thing it does is block that worker for the whole hub
        // round-trip. A job queued from here lands behind the turn that queued
        // it: with no second free worker it cannot run until the turn ends, and
        // by then the turn's own `finally` has cleared the claim. The result is
        // a feature that works on an idle queue and silently stops working
        // under exactly the load it exists for — which is how it was first
        // reported (typing showed, the message never did; typing survives
        // because its first beat is dispatched from the webhook, not from here).
        //
        // So the threshold is measured against the *projected* wait — what the
        // customer has already spent in the grouping window plus what the run
        // is assumed to add — rather than against the clock, which nothing here
        // is free to watch. A threshold that is still out of reach even with
        // that estimate is a genuinely long one, and only there is the job
        // worth queueing (and only there is a dedicated queue worth having).
        if ($delay <= AiHoldingMessage::ASSUMED_RUN_SECONDS) {
            // The claim stays held, so a job armed earlier by the media branch
            // cannot say the same thing a second time; the turn's `finally`
            // releases it.
            $this->deliverAiHoldingMessage($flowState, $node, $config, $media, (int) $last->id);

            return;
        }

        SendAiHoldingMessage::dispatch($flowState->id, $node->id, $token, (int) $last->id, $media)
            ->delay(now()->addSeconds($delay))
            ->onQueue(AiHoldingMessage::queue());
    }

    /** Disarm a holding message that has not fired. */
    protected function clearAiHoldingMessage(Conversation $conversation): void
    {
        Cache::forget($this->aiHoldingKey($conversation->id));
    }

    /**
     * Send the holding message — unless, by now, there is no longer a wait to
     * apologise for.
     *
     * Reached only from SendAiHoldingMessage. Every check here asks the same
     * question the turn's own guards ask: is this still true? The job was queued
     * seconds ago, and in those seconds the model may have answered, a person
     * may have taken the conversation, or the flow may have moved on — and a
     * "só um instante" landing under any of those is worse than the silence it
     * was meant to fill.
     */
    public function sendAiHoldingMessage(int $flowStateId, int $nodeId, string $token, int $afterMessageId, bool $media): void
    {
        // Every abandoned path says why. There are seven of them, they are all
        // correct, and a silent one leaves "the message never arrived" with no
        // way to tell a working guard from a broken feature — which is how the
        // queueing bug above stayed invisible until somebody watched a real
        // conversation.
        $skip = function (string $why) use ($flowStateId, $nodeId): void {
            Log::info('FlowExecutor: AIAgent holding message not sent', [
                'flow_state_id' => $flowStateId,
                'node_id' => $nodeId,
                'reason' => $why,
            ]);
        };

        $flowState = FlowState::find($flowStateId);

        if (! $flowState || $flowState->status !== FlowStateStatus::Running) {
            $skip('flow no longer running');

            return;
        }

        $conversation = $flowState->conversation;

        if (! $conversation) {
            $skip('conversation gone');

            return;
        }

        // Pulled rather than read: the claim is spent here whatever the checks
        // below decide, so a turn that drags on cannot end up sending a second.
        if (Cache::pull($this->aiHoldingKey($conversation->id)) !== $token) {
            $skip('the wait it was armed for is over');

            return;
        }

        $node = $flowState->currentNode;

        if (! $node || $node->id !== $nodeId || ! $node->type->isAiAgent()) {
            $skip('the flow moved to another node');

            return;
        }

        $this->localize($flowState, $node);

        if (! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            $skip('somebody took the conversation');

            return;
        }

        // The answer beat us to it. The token is normally cleared when the turn
        // ends, but that clear and this job can be in flight at the same time,
        // and only one of them is looking at the thread.
        $answered = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', SenderType::Outgoing)
            ->where('message_type', '!=', MessageType::Info)
            ->where('id', '>', $afterMessageId)
            ->exists();

        if ($answered) {
            $skip('the answer already landed');

            return;
        }

        $config = AiHoldingMessage::config($node->data ?? []);

        if (! $config['enabled']) {
            $skip('the node has no lines to send');

            return;
        }

        $this->deliverAiHoldingMessage($flowState, $node, $config, $media, $afterMessageId);
    }

    /**
     * Put one holding line in front of the customer.
     *
     * Split from the guards above because it has two callers with genuinely
     * different knowledge: the job, which has to re-establish that the wait is
     * still owed, and the turn itself, which is standing in the middle of that
     * wait and already knows.
     *
     * @param  array{enabled: bool, after_seconds: int, messages: array<int, string>, media_messages: array<int, string>}  $config
     * @param  int  $seed  the message the line is about — also what rotates it
     */
    protected function deliverAiHoldingMessage(FlowState $flowState, FlowNode $node, array $config, bool $media, int $seed): void
    {
        $conversation = $flowState->conversation;
        $text = AiHoldingMessage::pick($config, $media, $seed);

        if ($text === null) {
            return;
        }

        $text = trim($this->interpolateVariables($text, $flowState));

        if ($text === '') {
            return;
        }

        try {
            $message = $this->messageService->sendMessage($conversation, [
                'message' => $text,
            ]);

            if ($message) {
                $message->update([
                    'sent_by_flow_id' => $flowState->flow_id,
                    'sent_by_ai_hub_agent_id' => $node->data['ai_hub_agent_id'] ?? null,
                    'meta' => array_merge((array) ($message->meta ?? []), [
                        // Read by AiConversationContext, which must leave it out
                        // of the transcript: it is our sentence, it tells the
                        // agent nothing, and everything in that block is scanned
                        // by the hub's handoff detector.
                        AiHoldingMessage::META_FLAG => true,
                        'ai_hub_agent_id' => $node->data['ai_hub_agent_id'] ?? null,
                    ]),
                ]);

                broadcast(new MessageReceived($message));
            }

            Log::info('FlowExecutor: AIAgent holding message sent', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'media' => $media,
            ]);
        } catch (\Throwable $th) {
            // A courtesy that failed to send is not a failure worth retrying —
            // by the next attempt the answer itself would be on its way.
            Log::warning('FlowExecutor: failed to send the AIAgent holding message', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /** Where the pending follow-up for this node is claimed in the flow state. */
    protected function aiFollowUpKey(int $nodeId): string
    {
        return "_ai_follow_up_{$nodeId}";
    }

    /**
     * Arm step $step of the node's follow-up, counted from now.
     *
     * The claim records the newest message in the thread at this moment: any
     * customer message after it means they answered, and the job steps aside
     * even if the token it carries has not been cleared yet.
     */
    protected function armAiFollowUp(FlowState $flowState, FlowNode $node, int $step = 0): void
    {
        $config = AiFollowUp::config($node->data ?? []);
        $key = $this->aiFollowUpKey($node->id);

        $flowState->refresh();
        $stateData = $flowState->state_data ?? [];

        if (! $config['enabled'] || ! isset($config['steps'][$step])) {
            if (array_key_exists($key, $stateData)) {
                unset($stateData[$key]);
                $flowState->update(['state_data' => $stateData]);
            }

            return;
        }

        $token = (string) Str::uuid();
        $delayMinutes = $config['steps'][$step]['delay_minutes'];

        $stateData[$key] = [
            'token' => $token,
            'step' => $step,
            'after_message_id' => (int) Message::where('conversation_id', $flowState->conversation_id)->max('id'),
            'due_at' => now()->addMinutes($delayMinutes)->toIso8601String(),
        ];
        $flowState->update(['state_data' => $stateData]);

        SendAiFollowUp::dispatch($flowState->id, $node->id, $token)
            ->delay(now()->addMinutes($delayMinutes));

        Log::info('FlowExecutor: AIAgent follow-up armed', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'step' => $step + 1,
            'delay_minutes' => $delayMinutes,
        ]);
    }

    /**
     * Send one follow-up step — unless, by now, the customer is not silent.
     *
     * Reached only from SendAiFollowUp. Every abandoned path says why, for the
     * same reason the holding message does: "the follow-up never arrived" has
     * to be tellable apart from a guard doing its job.
     */
    public function runAiFollowUp(int $flowStateId, int $nodeId, string $token): void
    {
        $skip = function (string $why) use ($flowStateId, $nodeId): void {
            Log::info('FlowExecutor: AIAgent follow-up not sent', [
                'flow_state_id' => $flowStateId,
                'node_id' => $nodeId,
                'reason' => $why,
            ]);
        };

        $flowState = FlowState::find($flowStateId);

        if (! $flowState || $flowState->status !== FlowStateStatus::Running) {
            $skip('flow no longer running');

            return;
        }

        $claim = ($flowState->state_data ?? [])[$this->aiFollowUpKey($nodeId)] ?? null;

        if (! is_array($claim) || ($claim['token'] ?? null) !== $token) {
            $skip('the silence it was armed for is over');

            return;
        }

        $node = $flowState->currentNode;
        $conversation = $flowState->conversation;

        if (! $node || $node->id !== $nodeId || ! $node->type->isAiAgent()) {
            $skip('the flow moved to another node');

            return;
        }

        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            $skip('somebody took the conversation');

            return;
        }

        $config = AiFollowUp::config($node->data ?? []);
        $step = (int) ($claim['step'] ?? 0);

        if (! $config['enabled'] || ! isset($config['steps'][$step])) {
            $this->clearAiFollowUp($flowState, $nodeId);
            $skip('the node no longer follows up');

            return;
        }

        // The second fence: the customer may have written while this job was
        // already on its way, before the turn that clears the token ran.
        $replied = Message::where('conversation_id', $conversation->id)
            ->where('sender_type', SenderType::Incoming)
            ->where('message_type', '!=', MessageType::Info)
            ->where('id', '>', (int) ($claim['after_message_id'] ?? 0))
            ->exists();

        if ($replied || ! empty(($flowState->state_data ?? [])[$this->aiDebounceKey($nodeId)])) {
            $skip('the customer replied');

            return;
        }

        // A free-form message after the window closes is accepted by WhatsApp
        // and then fails — the thread would show a nudge nobody received.
        if (! MessagingWindow::isOpen($conversation)) {
            $this->clearAiFollowUp($flowState, $nodeId);
            $skip('the messaging window is closed');

            return;
        }

        $agent = AiHubAgent::find(($node->data ?? [])['ai_hub_agent_id'] ?? null);

        if (! $agent) {
            $this->clearAiFollowUp($flowState, $nodeId);
            $skip('the node has no agent');

            return;
        }

        // A turn holding the conversation means the customer just wrote.
        $lock = Cache::lock($this->aiTurnLockKey($conversation->id), self::AI_TURN_LOCK_SECONDS);

        if (! $lock->get()) {
            $skip('an AI turn is running');

            return;
        }

        try {
            $flowState->refresh();
            $claim = ($flowState->state_data ?? [])[$this->aiFollowUpKey($nodeId)] ?? null;

            if (! is_array($claim) || ($claim['token'] ?? null) !== $token || $flowState->current_node_id !== $nodeId) {
                $skip('the silence it was armed for is over');

                return;
            }

            $lastMessageAt = Message::where('conversation_id', $conversation->id)->latest('id')->value('created_at');
            $silentMinutes = $lastMessageAt ? (int) Carbon::parse($lastMessageAt)->diffInMinutes(now(), absolute: true) : 0;

            LiveActivity::aiThinking($conversation, $node);

            $run = $this->aiAgentHubService->runAgent(
                $agent,
                $conversation,
                AiFollowUp::prompt($step + 1, count($config['steps']), max(1, $silentMinutes), $config['steps'][$step]['instruction']),
                $flowState->id,
                $node->id,
                metadata: ['purpose' => 'follow_up', 'followUpStep' => $step + 1],
            );

            if (! $this->stillWithTheFlow($conversation) || ! empty(($run->metadata ?? [])['responseSuppressed'])) {
                $skip('the conversation left the AI during the run');

                return;
            }

            $text = trim((string) $run->output_message);

            if ($text === '') {
                $this->clearAiFollowUp($flowState, $nodeId);
                $skip('the agent returned nothing');

                return;
            }

            // The customer may have answered while the model was writing; a
            // nudge landing under their reply reads as not listening.
            $answeredMeanwhile = Message::where('conversation_id', $conversation->id)
                ->where('sender_type', SenderType::Incoming)
                ->where('message_type', '!=', MessageType::Info)
                ->where('id', '>', (int) ($claim['after_message_id'] ?? 0))
                ->exists();

            if ($answeredMeanwhile) {
                $skip('the customer replied during the run');

                return;
            }

            $message = $this->messageService->sendMessage($conversation, ['message' => $text]);

            if ($message) {
                $this->stampAiMessage($message, $flowState, $agent, $run, [
                    AiFollowUp::META_FLAG => $step + 1,
                ]);
                $run->update(['message_id' => $message->id]);
            }

            // A handoff the hub detected on our own synthetic prompt is not the
            // customer asking for anything — they have not said a word.
            if ($run->handoff_triggered) {
                Log::info('FlowExecutor: AIAgent follow-up ignored a hub handoff signal', [
                    'node_id' => $nodeId,
                    'conversation_id' => $conversation->id,
                    'run_id' => $run->id,
                ]);
            }

            Log::info('FlowExecutor: AIAgent follow-up sent', [
                'node_id' => $nodeId,
                'conversation_id' => $conversation->id,
                'step' => $step + 1,
                'run_id' => $run->id,
            ]);

            $this->armAiFollowUp($flowState, $node, $step + 1);
        } catch (\Throwable $th) {
            // A nudge, not an answer owed: no handoff, no retry.
            Log::warning('FlowExecutor: AIAgent follow-up failed', [
                'node_id' => $nodeId,
                'conversation_id' => $conversation->id,
                'step' => $step + 1,
                'error' => $th->getMessage(),
            ]);

            $this->clearAiFollowUp($flowState, $nodeId);
        } finally {
            LiveActivity::idle($conversation);
            $lock->release();
        }
    }

    protected function clearAiFollowUp(FlowState $flowState, int $nodeId): void
    {
        $flowState->refresh();
        $stateData = $flowState->state_data ?? [];

        if (array_key_exists($this->aiFollowUpKey($nodeId), $stateData)) {
            unset($stateData[$this->aiFollowUpKey($nodeId)]);
            $flowState->update(['state_data' => $stateData]);
        }
    }

    /**
     * Assemble one AI turn out of what the customer has actually sent, and run
     * it: their text, the screenshots that text is about, and the voice notes
     * they sent instead of text.
     *
     * Everything since the last turn goes in, not just the newest message.
     * "Here's the error" followed a second later by the screenshot is one
     * thought split across two messages, and answering only the half that
     * arrived last is how the agent ends up asking for something it was
     * already given.
     *
     * Reached only through runScheduledAiTurn(), which holds the conversation
     * lock for the duration — nothing here guards against a second turn
     * running alongside it.
     */
    protected function runAIAgentTurn(FlowState $flowState, FlowNode $node): void
    {
        $stateData = $flowState->state_data ?? [];
        $watermark = $stateData["_ai_last_processed_message_id_{$node->id}"] ?? null;

        $messages = $this->pendingAiMessages(
            $flowState,
            is_numeric($watermark) ? (int) $watermark : null
        );

        if ($messages->isEmpty()) {
            // Nothing is owed, so nothing is being written. An indicator left
            // running here would be the ghost API Way in particular never
            // clears on its own.
            AiTypingPresence::stop($flowState->conversation);

            return;
        }

        if ($this->awaitingMediaDownload($messages)) {
            // Hold the turn. DownloadInboundMedia calls resumeAfterMedia() the
            // moment the file lands (or gives up), and nothing here has been
            // marked processed, so the same messages will be picked up again.
            Log::info('FlowExecutor: AIAgent turn deferred, waiting for media download', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'message_ids' => $messages->pluck('id')->all(),
            ]);

            LiveActivity::aiMedia($flowState->conversation, $node);

            // The longest wait of the three, and the only one the customer has
            // a reason to expect: they sent a file. The indicator stays up —
            // this turn is coming back through resumeAfterMedia(), which is
            // also what will eventually clear both.
            $this->scheduleAiHoldingMessage($flowState, $node, $messages, media: true);

            return;
        }

        // Capped newest-first, so the media that survives a burst is the recent
        // one — then flipped back, so what the agent sees is in the order the
        // text below refers to it. The messages travel alongside because a
        // transcription has to find its way back to the voice note it came from.
        $entries = array_reverse(AiAttachments::forMessagesWithSources($messages->reverse()));

        $text = trim($messages->map(function (Message $message) {
            $body = trim((string) $message->body);

            return $body !== '' ? $body : AiAttachments::describe($message);
        })->implode("\n"));

        // "Me responde por áudio" is an instruction about the whole
        // conversation, so it is read before the run and remembered after it.
        $this->rememberVoicePreference($flowState, $node, $messages->pluck('body'));

        $spokenTo = $messages->contains(fn (Message $message) => $message->message_type === MessageType::Audio);

        // What the hub never saw — the flow's own messages before this node,
        // the customer's answers to them, an agent who wrote in between —
        // travels ahead of the customer's words, once.
        [$context, $contextSeenUpTo] = AiConversationContext::build(
            $flowState->conversation,
            (int) ($stateData["_ai_context_seen_{$node->id}"] ?? 0),
            $messages
        );

        // The hub round-trip is the longest silence in the whole path, and the
        // only one where something really is happening. Cleared in `finally`
        // so a run that throws does not leave the thread spinning — the ttl
        // would eventually do it, but minutes later.
        LiveActivity::aiThinking($flowState->conversation, $node);

        // Armed, not sent: if the model answers before it fires, the job finds
        // the reply already in the thread and steps aside. What the customer
        // must never get is an apology for a delay, followed immediately by the
        // answer that made it a lie.
        $this->scheduleAiHoldingMessage(
            $flowState,
            $node,
            $messages,
            media: AiHoldingMessage::isMediaTurn($messages),
        );

        $input = AiConversationContext::compose($context, $text);

        // A welcome held back for this answer goes out right before it, and the
        // agent is told so: two greetings in two adjacent bubbles read as a bot
        // that is not listening to itself.
        if (! empty($stateData[$this->aiHeldWelcomeKey($node->id)])) {
            $input = AiConversationContext::precededByWelcome(
                $this->interpolateVariables((string) (($node->data ?? [])['welcoming_message'] ?? ''), $flowState),
                $input
            );
        }

        // An incident is live on this connection: the agent hears about it
        // before the customer's words, so it does not troubleshoot an outage
        // the business already announced (IncidentAiContext).
        $input = IncidentAiContext::prepend($flowState->conversation, $input);

        try {
            $this->handleAIAgentInput(
                $flowState,
                $node,
                $input,
                (int) $messages->last()->id,
                $entries,
                $spokenTo,
                $contextSeenUpTo
            );
        } finally {
            LiveActivity::idle($flowState->conversation);

            // The turn is over — answered, handed off, or thrown. All three end
            // the wait, so both signs of it come down together: the scheduled
            // courtesy is disarmed before it can contradict what just went out,
            // and the indicator is withdrawn on the channels that need telling.
            $this->clearAiHoldingMessage($flowState->conversation);
            AiTypingPresence::stop($flowState->conversation);
        }

        // Second pass over the same messages, now that their voice notes have
        // been written down: a request made out loud only becomes readable
        // once the hub has answered, and it has to count for the next turn.
        $this->rememberVoicePreference(
            $flowState,
            $node,
            $messages->map(fn (Message $message) => data_get($message->meta, 'transcription.text'))
        );
    }

    /**
     * Record whether the customer has asked to be answered out loud (or asked
     * us to stop), and return what stands now.
     *
     * Sticky, unlike a voice note: the request is about the conversation, not
     * about the message it arrived in. Only an explicit signal moves it, so
     * every ordinary message leaves the setting exactly as it was.
     *
     * @param  Collection<int, string|null>|iterable<string|null>  $texts
     */
    protected function rememberVoicePreference(FlowState $flowState, FlowNode $node, iterable $texts): bool
    {
        $signal = null;

        // Last word wins: "manda áudio... na verdade escreve" is one person
        // changing their mind inside a single burst.
        foreach ($texts as $text) {
            $signal = AiVoiceReply::requestSignal($text) ?? $signal;
        }

        $key = "_ai_voice_{$node->id}";

        // Re-read: the run between the two passes writes state_data of its own,
        // and merging into a stale copy would undo it.
        $flowState->refresh();
        $stateData = $flowState->state_data ?? [];

        if ($signal === null) {
            return (bool) ($stateData[$key] ?? false);
        }

        if ((bool) ($stateData[$key] ?? false) === $signal) {
            return $signal;
        }

        $stateData[$key] = $signal;
        $flowState->update(['state_data' => $stateData]);

        Log::info('FlowExecutor: AIAgent voice preference changed', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'speak' => $signal,
        ]);

        return $signal;
    }

    /**
     * The incoming messages this turn owes an answer to, oldest first.
     *
     * $lastProcessedId is null only when no welcome turn has run — the key is
     * always written once it has. When the welcome went out alongside an
     * opening the AI is meant to answer, it holds the id the node's entry found
     * already answered (zero in a conversation nobody had written to yet), so
     * everything the customer sent after it is still owed a reply.
     *
     * @return Collection<int, Message>
     */
    protected function pendingAiMessages(FlowState $flowState, ?int $lastProcessedId): Collection
    {
        $query = Message::where('conversation_id', $flowState->conversation_id)
            ->where('sender_type', SenderType::Incoming)
            ->whereNull('unsend_at')
            // Taps on another system's buttons were answered by that system.
            ->exceptExternalAutomation()
            ->exceptIncidentHandled();

        if ($lastProcessedId === null) {
            // No watermark at all: the defensive path — answer the newest
            // message rather than replaying a history the agent never saw.
            return $query->latest('id')->limit(1)->get();
        }

        return $query->where('id', '>', $lastProcessedId)
            ->orderByDesc('id')
            ->limit(self::AI_MAX_INPUT_MESSAGES)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * True while one of these messages carries media whose bytes are still in
     * flight and recent enough to be worth waiting for.
     *
     * Which media that is, and why, is AiAttachments::awaitingMedia's call —
     * the same rule that decides what would have been attached had it landed.
     */
    protected function awaitingMediaDownload(Collection $messages): bool
    {
        $cutoff = now()->subSeconds(self::AI_MEDIA_WAIT_SECONDS);

        return $messages->contains(fn (Message $message) => AiAttachments::awaitingMedia($message)
            && $message->created_at !== null
            && $message->created_at->gt($cutoff));
    }

    /**
     * Re-enter an AI turn that was held back for this message's download.
     *
     * Called by DownloadInboundMedia once the file is on disk (or once it has
     * given up on it). Every guard here answers the same question — is this
     * still the message the agent is waiting on? — because between the webhook
     * and the queue worker the conversation may have been handed to a human,
     * resolved, or moved on to a turn that already went out without the image.
     */
    public function resumeAfterMedia(Message $message): void
    {
        $conversation = $message->conversation;

        if (! $conversation
            || $conversation->isGroup()
            || $message->sender_type !== SenderType::Incoming) {
            return;
        }

        if (! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return;
        }

        $flowState = FlowState::where('conversation_id', $conversation->id)->first();

        if (! $flowState || $flowState->status !== FlowStateStatus::Running) {
            return;
        }

        $node = $flowState->currentNode;
        $this->localize($flowState, $node);

        // A receipt node holding out for this very file: it is here (or it
        // failed to arrive, which the check reports as unreadable).
        if ($node && $node->type === NodeType::Receipt) {
            $waiting = ($flowState->state_data ?? [])[ReceiptNodes::stateKey($node->id)] ?? null;

            if (is_array($waiting) && (int) ($waiting['checking'] ?? 0) === $message->id) {
                CheckFlowReceipt::dispatch($flowState->id, $node->id, $message->id);
            }

            return;
        }

        if (! $node || ! $node->type->isAiAgent()) {
            return;
        }

        $stateData = $flowState->state_data ?? [];

        // Turn zero means the node has not sent its welcome yet. Entering it is
        // executeAIAgentNode's job, and if that turn is owed an answer too it
        // arms one of its own — which lands here again, with the count moved.
        if ((int) ($stateData["_ai_turns_{$node->id}"] ?? 0) === 0) {
            return;
        }

        if ($message->id <= (int) ($stateData["_ai_last_processed_message_id_{$node->id}"] ?? 0)) {
            return;
        }

        // A turn is already armed and has not fired yet: the customer is still
        // typing, and that job will pick this file up along with whatever else
        // they send. Running now would answer a half-finished thought and undo
        // the wait it is serving.
        if (($stateData[$this->aiDebounceKey($node->id)] ?? null) !== null) {
            return;
        }

        Log::info('FlowExecutor: media landed, running the AI turn it was holding', [
            'node_id' => $node->id,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'attachment_status' => $message->attachment_status?->value,
        ]);

        // Straight through the arming path so the conversation lock still
        // applies, but with no wait: the download already spent it.
        $this->dispatchAiTurnNow($flowState, $node);
    }

    /**
     * Arm a turn that is due immediately — the customer has already waited on
     * something other than themselves.
     */
    protected function dispatchAiTurnNow(FlowState $flowState, FlowNode $node): void
    {
        $token = (string) Str::uuid();

        $stateData = $flowState->state_data ?? [];
        $stateData[$this->aiDebounceKey($node->id)] = $token;
        unset($stateData[$this->aiFollowUpKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        AiTypingPresence::start($flowState->conversation);

        RunAiAgentTurn::dispatch($flowState->id, $node->id, $token);
    }

    /**
     * Send the configured welcoming message — or hold it for the AI's first
     * answer — and advance the turn counter.
     *
     * $watermark is the id of the last message the welcome is taken to have
     * answered — pass the entry watermark when the AI is about to answer the
     * opening itself, which leaves it unprocessed and therefore inside the
     * turn that follows. Its absence is what tells a later turn that no
     * welcome has happened at all.
     *
     * $holdForAnswer leaves the message unsent and marks it held: the turn that
     * answers the opening sends it immediately before the reply.
     */
    protected function sendAIAgentWelcome(FlowState $flowState, FlowNode $node, string $welcomingMessage, int $watermark, bool $holdForAnswer = false): void
    {
        if (! $holdForAnswer) {
            $this->deliverAIAgentWelcome($flowState, $node, $welcomingMessage);
        }

        $stateData = $flowState->state_data ?? [];
        $stateData["_ai_turns_{$node->id}"] = ($stateData["_ai_turns_{$node->id}"] ?? 0) + 1;
        $stateData["_ai_last_processed_message_id_{$node->id}"] = $watermark;

        if ($holdForAnswer) {
            $stateData[$this->aiHeldWelcomeKey($node->id)] = true;
        }

        $flowState->update(['state_data' => $stateData]);

        // A greeting the customer never answered is the first silence a
        // follow-up exists for. A held welcome is not one: it goes out with
        // the answer, and the turn that sends it arms the chain itself.
        if (! $holdForAnswer) {
            $this->armAiFollowUp($flowState, $node);
        }

        Log::info($holdForAnswer
            ? 'FlowExecutor: AIAgent welcoming message held for the first answer'
            : 'FlowExecutor: AIAgent welcoming message sent', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'answered_messages_up_to' => $watermark,
            ]);
    }

    /** Where a welcome held back for the first answer is marked. */
    protected function aiHeldWelcomeKey(int $nodeId): string
    {
        return "_ai_welcome_held_{$nodeId}";
    }

    /** The welcoming message itself, stamped as the agent's own opening. */
    protected function deliverAIAgentWelcome(FlowState $flowState, FlowNode $node, string $welcomingMessage): void
    {
        $conversation = $flowState->conversation;
        $welcomingMessage = trim($this->interpolateVariables($welcomingMessage, $flowState));

        if ($welcomingMessage === '') {
            return;
        }

        try {
            $message = $this->messageService->sendMessage($conversation, [
                'message' => $welcomingMessage,
            ]);

            if ($message) {
                $message->update([
                    'sent_by_flow_id' => $flowState->flow_id,
                    'sent_by_ai_hub_agent_id' => $node->data['ai_hub_agent_id'] ?? null,
                    'meta' => array_merge((array) ($message->meta ?? []), [
                        'ai_welcome' => true,
                        'ai_hub_agent_id' => $node->data['ai_hub_agent_id'] ?? null,
                    ]),
                ]);

                broadcast(new MessageReceived($message));
            }
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Failed to send AIAgent welcoming message', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Handle user input for an AIAgent node: call the hub, relay the reply
     * to the contact, and decide whether to keep looping on this node or
     * hand off to the next node.
     *
     * Callers reach this through runAIAgentTurn(), which is what decides what
     * "the input" is — the text and the images that come with it.
     *
     * Handoff path (move to next node):
     *   - Safety-net: turn counter exceeds AI_MAX_TURNS
     *   - Error path: hub call throws (fail open to human)
     *
     * Note: hub-side handoff signal (humanRequested / angryCustomer /
     * outOfScope) is not yet wired here. Once the hub exposes a handoff
     * field in the /runs response, parse it from the run record and call
     * moveToNextNode() with the reason stored in state_data.
     */
    protected function handleAIAgentInput(
        FlowState $flowState,
        FlowNode $node,
        string $userInput,
        ?int $sourceMessageId = null,
        array $attachmentEntries = [],
        bool $customerSpoke = false,
        ?int $contextSeenUpTo = null
    ): void {
        $attachments = array_column($attachmentEntries, 'attachment');

        $data = $node->data;
        $conversation = $flowState->conversation;
        $stateData = $flowState->state_data ?? [];
        $turnsKey = "_ai_turns_{$node->id}";
        $reasonKey = "_ai_handoff_reason_{$node->id}";
        $lastProcessedKey = "_ai_last_processed_message_id_{$node->id}";

        // A welcome held back for this answer (executeAIAgentNode). Taken off
        // the state copy here, so that every write below persists it as gone:
        // one restored from a stale copy greets the customer a second time on
        // the next turn.
        $heldWelcomeKey = $this->aiHeldWelcomeKey($node->id);
        $welcomeHeld = ! empty($stateData[$heldWelcomeKey]);
        unset($stateData[$heldWelcomeKey]);

        // Sent right before whatever the customer receives next — the answer,
        // or a handoff when the AI could not give one. Never over a person who
        // took the conversation: their accept message is the greeting now.
        $sendHeldWelcome = function () use (&$welcomeHeld, $flowState, $node, $data, $conversation): void {
            if (! $welcomeHeld) {
                return;
            }

            $welcomeHeld = false;

            if (! $this->stillWithTheFlow($conversation)) {
                return;
            }

            $this->deliverAIAgentWelcome($flowState, $node, (string) ($data['welcoming_message'] ?? ''));
        };

        if ($sourceMessageId !== null) {
            $stateData[$lastProcessedKey] = $sourceMessageId;

            // Moved with the input and for the same reason: the transcript is
            // in this run's message, so the hub has it from here on.
            if ($contextSeenUpTo !== null) {
                $stateData["_ai_context_seen_{$node->id}"] = $contextSeenUpTo;
            }

            // Written before the hub is called, not after it answers. The model
            // takes seconds, and a message that lands in that gap belongs to the
            // next turn — held in memory only, the watermark would still read as
            // unanswered and the same messages would be assembled a second time.
            $flowState->update(['state_data' => $stateData]);
        } elseif ($welcomeHeld) {
            $flowState->update(['state_data' => $stateData]);
        }

        $turns = $stateData[$turnsKey] ?? 0;

        if ($turns >= self::AI_MAX_TURNS) {
            Log::warning('FlowExecutor: AIAgent max turns exceeded, forcing handoff', [
                'node_id' => $node->id,
                'turns' => $turns,
                'limit' => self::AI_MAX_TURNS,
            ]);

            $stateData[$reasonKey] = 'max_turns_exceeded';
            $flowState->update(['state_data' => $stateData]);
            $sendHeldWelcome();
            $this->routeHandoff($flowState, $node, 'max_turns_exceeded', false);

            return;
        }

        $agentId = $data['ai_hub_agent_id'] ?? null;
        $agent = $agentId ? AiHubAgent::find($agentId) : null;

        if (! $agent) {
            Log::error('FlowExecutor: AIAgent node has no valid agent, handing off', [
                'node_id' => $node->id,
                'ai_hub_agent_id' => $agentId,
            ]);

            $stateData[$reasonKey] = 'agent_missing';
            $flowState->update(['state_data' => $stateData]);
            $sendHeldWelcome();
            $this->routeHandoff($flowState, $node, 'agent_missing', false);

            return;
        }

        $voice = AiVoiceReply::config($data);

        // Decided from the customer's side, because it has to be: the voice is
        // generated during the run, so asking for it comes before a word of the
        // answer exists. What the answer turns out to say is judged afterwards.
        $decision = AiDeliveryPolicy::decide(
            $voice['mode'],
            $conversation->connection->channel,
            $customerSpoke,
            (bool) ($stateData["_ai_voice_{$node->id}"] ?? false),
            (bool) ($stateData["_ai_last_spoken_{$node->id}"] ?? false),
        );

        $speak = AiDeliveryPolicy::speaks($decision);

        // The AI is about to answer, so the conversation is the AI's — also when
        // it had been handed back to the queue and the flow stayed parked on
        // this node (always-AI with nothing wired after it). No-op when it is
        // already in the AI tab.
        $this->markAiHandling($conversation);

        try {
            $tools = $this->aiToolsFor($node, $conversation, $agent);

            $run = $this->aiAgentHubService->runAgent(
                $agent,
                $conversation,
                // Offering tools is not enough on its own: an agent whose
                // prompt lists products and prices answers from the prompt and
                // never looks (conversation #28295). The preamble says which
                // source wins. Absent without tools, so a plain AI Agent
                // node's message is exactly what it was.
                AiToolNodes::preamble($tools, $conversation->connection->tenant?->displayTimezone()).$userInput,
                $flowState->id,
                $node->id,
                attachments: $attachments,
                responseAudio: $speak ? AiVoiceReply::options($voice, $conversation->connection->channel, $conversation->connection->tenant) : [],
                inputAudio: AiTranscription::options($data, $attachments, $conversation->connection->tenant),
                tools: $tools,
            );

            // Before the reply is sent: the transcription belongs to the
            // customer's message, and an agent reading the thread from the top
            // should not find the answer above the question.
            AiTranscripts::store($run, $attachmentEntries);

            // The model takes seconds, and "Assumir da IA" is offered for exactly
            // those seconds. If a person took the conversation meanwhile, their
            // accept message is already in the thread: a bot reply landing under
            // it would talk over them, and a handoff would undo the assignment.
            // The run is spent either way; its reply is not sent.
            if (! $this->stillWithTheFlow($conversation) || $this->pausedMeanwhile($flowState)) {
                Log::info('FlowExecutor: AIAgent reply dropped, a person took the conversation during the run', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                    'run_id' => $run->id,
                ]);

                return;
            }

            // The hub stopped the run because our tool endpoint said a person
            // has the conversation, or it is closed, or the flow moved on
            // (409 → CANCELLED + responseSuppressed). Silence is the answer:
            // replying would talk over the person, and handing off again would
            // undo whatever they just did.
            if (! empty(($run->metadata ?? [])['responseSuppressed'])) {
                Log::info('FlowExecutor: AIAgent run suppressed by the hub, nothing to send', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                    'run_id' => $run->id,
                ]);

                return;
            }

            $replyText = $run->output_message;

            if (! empty($replyText)) {
                $sendHeldWelcome();
                $this->deliverAiReply($flowState, $node, $conversation, $agent, $run, $replyText, $decision);
            } else {
                // Nothing to send, and staying on the node means the customer
                // waits for a bot that has already given up. A human takes it
                // instead — the same ending as any other AI failure, because
                // from where the customer is sitting it is the same failure.
                Log::warning('FlowExecutor: AIAgent run returned empty reply, handing off to human', [
                    'node_id' => $node->id,
                    'run_id' => $run->id,
                    'status' => $run->status,
                    'error' => $run->error,
                ]);

                $stateData[$reasonKey] = 'error';
                $flowState->update(['state_data' => $stateData]);
                $sendHeldWelcome();
                $this->routeHandoff($flowState, $node, 'error', false);

                return;
            }

            if ($run->handoff_triggered) {
                $details = (array) ($run->handoff_details ?? []);
                $reason = $details['trigger']
                    ?? $details['reason']
                    ?? 'ai_requested';

                $stateData[$reasonKey] = $reason;
                $stateData[$turnsKey] = $turns + 1;
                $flowState->update(['state_data' => $stateData]);

                Log::info('FlowExecutor: AIAgent handoff signaled by hub', [
                    'node_id' => $node->id,
                    'run_id' => $run->id,
                    'reason' => $reason,
                    'handoff_details' => $details,
                ]);

                $this->routeHandoff($flowState, $node, $reason, true);

                return;
            }

            $stateData[$turnsKey] = $turns + 1;
            $flowState->update(['state_data' => $stateData]);

            // The agent has answered and the ball is in the customer's court:
            // start counting their silence.
            $this->armAiFollowUp($flowState, $node);

            Log::info('FlowExecutor: AIAgent turn completed, waiting for next user input', [
                'node_id' => $node->id,
                'turn' => $turns + 1,
                'run_id' => $run->id,
            ]);

            // Stay on this node — wait for the next user reply.
        } catch (CreditExhaustedException $th) {
            // Its own reason rather than the generic `error`: "the prepaid
            // balance is empty" is an account problem somebody can fix on the
            // Billing screen, not an outage to investigate.
            Log::warning('FlowExecutor: credit exhausted, handing off to human', [
                'node_id' => $node->id,
                'ai_hub_agent_id' => $agent->id,
                'balance_cents' => $th->balanceCents,
            ]);

            $stateData[$reasonKey] = 'credit_exhausted';
            $flowState->update(['state_data' => $stateData]);
            $sendHeldWelcome();
            $this->routeHandoff($flowState, $node, 'credit_exhausted', false);
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Error running AIAgent, handing off to human', [
                'node_id' => $node->id,
                'ai_hub_agent_id' => $agent->id,
                'error' => $th->getMessage(),
            ]);

            $stateData[$reasonKey] = 'error';
            $flowState->update(['state_data' => $stateData]);
            $sendHeldWelcome();
            $this->routeHandoff($flowState, $node, 'error', false);
        }
    }

    /**
     * Put the agent's answer in front of the customer, spoken or written.
     *
     * One rule governs the whole method: the customer is never left with
     * nothing. The voice can fail in three places this app does not control —
     * the hub may report `failed`, the file may not download before its
     * `expiresAt`, the channel may refuse the upload — and each of those falls
     * back to the words, which existed all along.
     *
     * @param  string  $decision  what AiDeliveryPolicy::decide() asked for
     */
    protected function deliverAiReply(
        FlowState $flowState,
        FlowNode $node,
        Conversation $conversation,
        AiHubAgent $agent,
        AiHubRun $run,
        string $replyText,
        string $decision
    ): void {
        // Now the answer exists, so the half of the policy that needed to read
        // it can run: a host and a port, a password, a walkthrough — things
        // nobody can act on by ear get the written version alongside the voice.
        $final = AiDeliveryPolicy::reconsider($decision, $replyText, (bool) $run->handoff_triggered);

        if ($final !== $decision) {
            Log::info('FlowExecutor: AIAgent answer is not one to listen to, sending the text as well', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'run_id' => $run->id,
                'from' => $decision,
                'to' => $final,
            ]);
        }

        $speak = AiDeliveryPolicy::speaks($final);

        // Written first when both are going out: reading is instant, and a
        // customer who has already read the answer can listen at their leisure.
        $sent = AiDeliveryPolicy::writes($final)
            ? $this->sendAiText($flowState, $conversation, $agent, $run, $replyText)
            : null;

        if ($speak) {
            $spoken = $this->sendAiVoice($flowState, $conversation, $agent, $run, $replyText);

            if ($spoken === null && $sent === null) {
                Log::warning('FlowExecutor: AIAgent voice reply failed, sending the text instead', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                    'run_id' => $run->id,
                ]);

                $sent = $this->sendAiText($flowState, $conversation, $agent, $run, $replyText);
            }

            $sent ??= $spoken;
        }

        // Remembered for the next turn: two voice notes in a row at somebody
        // who is typing reads as not listening.
        $this->rememberDelivery($flowState, $node, $speak && $sent !== null);

        if ($sent) {
            $run->update(['message_id' => $sent->id]);
        }
    }

    /** Whether the agent's last turn was spoken — read by the dynamic policy. */
    protected function rememberDelivery(FlowState $flowState, FlowNode $node, bool $spoken): void
    {
        $key = "_ai_last_spoken_{$node->id}";

        $flowState->refresh();
        $stateData = $flowState->state_data ?? [];

        if ((bool) ($stateData[$key] ?? false) === $spoken) {
            return;
        }

        $stateData[$key] = $spoken;
        $flowState->update(['state_data' => $stateData]);
    }

    /** The agent's reply as a text message. */
    protected function sendAiText(
        FlowState $flowState,
        Conversation $conversation,
        AiHubAgent $agent,
        AiHubRun $run,
        string $replyText
    ): ?Message {
        $message = $this->messageService->sendMessage($conversation, ['message' => $replyText]);

        return $message ? $this->stampAiMessage($message, $flowState, $agent, $run) : null;
    }

    /**
     * The agent's reply as a voice note.
     *
     * The words ride along in `meta.transcription` — the same field an
     * inbound voice note carries, rendered by the same bubble. Nothing is sent
     * twice: it is there so the thread stays readable for the human who takes
     * the conversation over, who would otherwise have to press play on every
     * bubble to find out what the bot promised.
     */
    protected function sendAiVoice(
        FlowState $flowState,
        Conversation $conversation,
        AiHubAgent $agent,
        AiHubRun $run,
        string $replyText
    ): ?Message {
        $audio = (array) data_get($run->metadata, 'responseAudio', []);
        $status = $audio['status'] ?? null;
        $url = $audio['url'] ?? null;

        if ($status !== 'generated' || ! is_string($url) || $url === '') {
            Log::warning('FlowExecutor: AIAgent asked for a voice reply and did not get one', [
                'conversation_id' => $conversation->id,
                'run_id' => $run->id,
                'status' => $status,
            ]);

            return null;
        }

        try {
            // The hub echoes the format it produced; when it does not, what we
            // asked this channel for is a better guess than a fixed default.
            $format = (string) ($audio['format'] ?? '') ?: AiVoiceReply::format($conversation->connection->channel);

            $file = AiVoiceReply::download($url, $format, $audio['mimeType'] ?? null);

            if ($file === null) {
                return null;
            }

            $message = $this->messageService->sendAudio($conversation, ['audio' => $file]);
        } catch (\Throwable $th) {
            Log::warning('FlowExecutor: sending the AI voice reply failed', [
                'conversation_id' => $conversation->id,
                'run_id' => $run->id,
                'error' => $th->getMessage(),
            ]);

            return null;
        }

        return $message
            ? $this->stampAiMessage($message, $flowState, $agent, $run, [
                'transcription' => ['text' => $replyText],
            ])
            : null;
    }

    /**
     * Mark a message as this agent's work and put it on the wire.
     *
     * @param  array<string, mixed>  $extraMeta
     */
    protected function stampAiMessage(
        Message $message,
        FlowState $flowState,
        AiHubAgent $agent,
        AiHubRun $run,
        array $extraMeta = []
    ): Message {
        $message->update([
            'sent_by_flow_id' => $flowState->flow_id,
            'sent_by_ai_hub_agent_id' => $agent->id,
            'meta' => array_merge((array) ($message->meta ?? []), [
                'ai_generated' => true,
                'ai_hub_run_id' => $run->id,
                'ai_hub_agent_id' => $agent->id,
            ], $extraMeta),
        ]);

        broadcast(new MessageReceived($message));

        return $message;
    }

    // ──────────────────────────────  Payment  ──────────────────────────────

    /**
     * Execute a Payment node — charge the customer and wait for the money.
     *
     * The charge is issued in the workspace's own gateway, its details become
     * flow variables, the customer is sent the means to pay, and the flow parks
     * here. What moves it on is the gateway, not the customer: FlowPaymentService
     * settles the charge (webhook, expiry job or sweep — whichever gets there
     * first) and calls resumeFromPayment(), which takes `paid` or `failed`.
     *
     * A charge that could not be created at all takes `failed` right away, with
     * a note for the agents saying why — "the bot asked for money and went
     * quiet" is the failure nobody can diagnose after the fact.
     */
    protected function executePaymentNode(FlowState $flowState, FlowNode $node): void
    {
        if ($this->pendingPaymentId($flowState, $node) !== null) {
            // Already waiting on a charge from this visit to the node. A second
            // charge for the same step is the one thing this node must never
            // do, whatever re-entered it.
            return;
        }

        $payments = new FlowPaymentService;

        try {
            $payment = $payments->createForNode(
                $flowState,
                $node,
                fn (string $template) => $this->interpolateVariables($template, $flowState),
            );
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Payment node failed before a charge existed', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'error' => $th->getMessage(),
            ]);

            $this->storePaymentVariables($flowState, null, 'Não foi possível gerar a cobrança.');
            $this->moveToNextNodeByBranch($flowState, $node, PaymentNodes::BRANCH_FAILED);

            return;
        }

        $this->storePaymentVariables($flowState, $payment);

        if ($payment->status !== FlowPaymentStatus::Pending) {
            $paid = $payment->status === FlowPaymentStatus::Paid;

            $payments->note($payment, $paid ? PaymentNodes::INFO_PAID : PaymentNodes::INFO_FAILED);
            $this->moveToNextNodeByBranch($flowState, $node, $paid ? PaymentNodes::BRANCH_PAID : PaymentNodes::BRANCH_FAILED);

            return;
        }

        // Parked before anything is sent: nobody can pay before they have the
        // code, so by the time a webhook could possibly arrive, the key it is
        // matched against is already here.
        $stateData = $flowState->state_data ?? [];
        $stateData[PaymentNodes::stateKey($node->id)] = $payment->id;
        $flowState->update(['state_data' => $stateData]);

        $this->sendPaymentMessages($flowState, $node, $payment);

        $payments->note($payment, PaymentNodes::INFO_CREATED);

        if ($payment->expires_at) {
            ExpireFlowPayment::dispatch($payment->id)->delay($payment->expires_at->copy()->addSeconds(30));
        }

        LiveActivity::flowPayment(
            $flowState->conversation,
            $node,
            $payment->amount_cents,
            $payment->currency,
            $payment->provider?->value,
            $payment->expires_at,
        );

        Log::info('FlowExecutor: Payment requested, waiting for the gateway', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'flow_payment_id' => $payment->id,
            'provider' => $payment->provider?->value,
        ]);
    }

    /**
     * The gateway settled a charge this flow issued — take the matching branch.
     *
     * Called by FlowPaymentService once, after the row left `pending`. Every
     * early return is a flow that stopped waiting in the meantime: an agent
     * took the conversation, the flow was edited and the node removed, or it
     * moved on by some other path. The charge is still recorded and noted in
     * the thread; only the automation is not replayed.
     */
    public function resumeFromPayment(FlowPayment $payment): void
    {
        // A reservation's charge: ReservationService::syncFromPayment already
        // confirmed or released the slot, and the AI tells the customer
        // (announceReservationDecision) — which also takes the node's
        // "Reservation confirmed" output. Nothing is waiting here.
        if ($payment->reservation_id !== null) {
            return;
        }

        // A cart the AI charged: its branches are the AI node's, and the turn
        // lock decides when they may be taken — see RunAiToolsPaymentBranch.
        if ($payment->order_id !== null) {
            RunAiToolsPaymentBranch::dispatch($payment->id);

            return;
        }

        $nodeId = (int) $payment->flow_node_id;
        $flowState = $payment->flow_state_id ? FlowState::find($payment->flow_state_id) : null;

        if (! $flowState || $nodeId <= 0 || $flowState->status !== FlowStateStatus::Running || (int) $flowState->current_node_id !== $nodeId) {
            Log::info('FlowExecutor: Payment settled, but the flow is no longer waiting on it', [
                'flow_payment_id' => $payment->id,
                'flow_state_id' => $payment->flow_state_id,
            ]);

            return;
        }

        $key = PaymentNodes::stateKey($nodeId);

        if ((int) (($flowState->state_data ?? [])[$key] ?? 0) !== (int) $payment->id) {
            return;
        }

        $conversation = $flowState->conversation;
        $node = FlowNode::find($nodeId);

        if (! $conversation || ! $node || $node->type !== NodeType::Payment
            || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return;
        }

        $paid = $payment->status === FlowPaymentStatus::Paid;

        $stateData = $flowState->state_data ?? [];
        unset($stateData[$key]);
        $stateData['payment_status'] = $payment->status->value;
        $stateData['payment_error'] = $paid ? null : $payment->failure_reason;
        $flowState->update(['state_data' => $stateData]);

        // Whatever the flow does next announces itself; this clears the
        // "waiting for payment" line in case the branch is unwired and nothing
        // does.
        LiveActivity::idle($conversation);

        Log::info('FlowExecutor: Payment settled, resuming the flow', [
            'flow_payment_id' => $payment->id,
            'conversation_id' => $conversation->id,
            'status' => $payment->status->value,
        ]);

        $this->moveToNextNodeByBranch($flowState, $node, $paid ? PaymentNodes::BRANCH_PAID : PaymentNodes::BRANCH_FAILED);
    }

    protected function pendingPaymentId(FlowState $flowState, FlowNode $node): ?int
    {
        $id = (int) (($flowState->state_data ?? [])[PaymentNodes::stateKey($node->id)] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * The charge's details as flow variables — written before the node's own
     * message goes out, so that message can say {{payment_amount}}, and kept
     * for every later node ({{payment_status}} in a condition, {{payment_value}}
     * in a pixel on the paid branch).
     */
    protected function storePaymentVariables(FlowState $flowState, ?FlowPayment $payment, ?string $error = null): void
    {
        $hasAmount = $payment !== null && $payment->amount_cents > 0;

        $stateData = array_merge($flowState->state_data ?? [], [
            'payment_id' => $payment?->reference,
            'payment_status' => $payment?->status->value ?? FlowPaymentStatus::Failed->value,
            'payment_amount' => $hasAmount ? $payment->formattedAmount() : null,
            'payment_value' => $hasAmount ? $payment->amountDecimal() : null,
            'payment_link' => $payment?->payment_url,
            'payment_pix_code' => $payment?->pix_code,
            'payment_error' => $error ?? $payment?->failure_reason,
        ]);

        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * What the customer receives: the node's message (with the link, when it
     * goes out), the QR image, and the copy-and-paste code on a bubble of its
     * own — alone, so a long-press copies exactly the code, which is how
     * people pay a Pix from the phone they are chatting on.
     */
    protected function sendPaymentMessages(FlowState $flowState, FlowNode $node, FlowPayment $payment, ?array $data = null): void
    {
        $data ??= $node->data ?? [];
        $text = trim((string) ($data['message'] ?? ''));

        $linkSent = PaymentNodes::sendsLink($data) && $payment->payment_url;

        if ($linkSent && ! str_contains($text, '{{payment_link}}')) {
            $text = trim($text."\n\n".$payment->payment_url);
        }

        $bubbles = [];

        if ($text !== '') {
            $bubbles[] = ['message_type' => 'text', 'body' => $text];
        }

        if ($payment->pix_code) {
            $qrUrl = PaymentNodes::sendsQrCode($data) ? $payment->qrImageUrl() : null;
            $copyPaste = PaymentNodes::sendsCopyPaste($data);

            if ($qrUrl) {
                $bubbles[] = ['message_type' => 'image', 'body' => '', 'attachment_url' => $qrUrl];
            }

            // A Pix nobody can see cannot be paid: with every other way of
            // delivering it switched off, the code goes out anyway.
            $delivered = $qrUrl || $copyPaste || $linkSent || str_contains($text, '{{payment_pix_code}}');

            if ($copyPaste || ! $delivered) {
                $bubbles[] = ['message_type' => 'text', 'body' => $payment->pix_code];
            }
        }

        foreach ($bubbles as $index => $bubble) {
            $this->sendMessageItem($flowState, $node, $bubble, $index);
        }
    }

    // ────────────────────────  AI with actions  ────────────────────────

    /**
     * The tool names this turn allows — empty for a plain AI Agent node, for
     * an ai_tools node with nothing ticked, and for every node while tools are
     * switched off platform-wide. Empty adds nothing to the run.
     *
     * Names only: the definitions live in the agent's catalog on the hub,
     * registered (and kept current) by AiToolHubSync right here, before the
     * run that needs them.
     *
     * @return list<string>
     */
    protected function aiToolsFor(FlowNode $node, Conversation $conversation, AiHubAgent $agent): array
    {
        if ($node->type !== NodeType::AiTools || ! AiToolNodes::enabled()) {
            return [];
        }

        $tenant = $conversation->connection->tenant;
        $names = AiToolCatalog::names($node, (int) $tenant->id);

        if ($names !== []) {
            app(AiToolHubSync::class)->ensure($agent, $tenant);
        }

        return $names;
    }

    /**
     * Charge a cart for the `create_payment` tool: the Payment node's steps —
     * issue, record the variables, send the means to pay, arm the expiry —
     * with the order's total as the amount.
     *
     * Called from inside the hub's run, so the Pix bubbles go out before the
     * model's reply; the tool result tells the model they did, so it does not
     * repeat the code.
     */
    public function chargeCartFromTool(FlowState $flowState, FlowNode $node, Order $order): FlowPayment
    {
        $payments = new FlowPaymentService;
        $config = AiToolNodes::paymentConfig($node->data ?? []);

        $payment = $payments->createForOrder(
            $flowState,
            $node,
            $order,
            $config,
            fn (string $template) => $this->interpolateVariables($template, $flowState),
        );

        if ($payment->status === FlowPaymentStatus::Failed) {
            // The cart stays open: the customer still wants these things, and
            // the next attempt (a fixed integration, a human) starts from them.
            $payments->note($payment, PaymentNodes::INFO_FAILED);

            return $payment;
        }

        app(OrderService::class)->markAwaitingPayment($order);

        $this->storePaymentVariables($flowState, $payment);
        $this->storeOrderVariables($flowState, $order);

        if ($payment->status !== FlowPaymentStatus::Pending) {
            // Settled on creation (a gateway that confirms at once). settle()
            // only moves a pending row, so the order is brought along here.
            $payments->note($payment, $payment->status === FlowPaymentStatus::Paid ? PaymentNodes::INFO_PAID : PaymentNodes::INFO_FAILED);
            app(OrderService::class)->syncFromPayment($payment);

            return $payment;
        }

        $this->sendPaymentMessages($flowState, $node, $payment, $config);
        $payments->note($payment, PaymentNodes::INFO_CREATED);

        if ($payment->expires_at) {
            ExpireFlowPayment::dispatch($payment->id)->delay($payment->expires_at->copy()->addSeconds(30));
        }

        Log::info('FlowExecutor: AI charged a cart', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'order_id' => $order->id,
            'flow_payment_id' => $payment->id,
        ]);

        return $payment;
    }

    /**
     * A cart the AI charged was settled — take the node's `paid` or
     * `payment_failed` output, if the author drew one.
     *
     * Runs under the conversation's AI turn lock (see RunAiToolsPaymentBranch):
     * the money can arrive while the model is still writing, and leaving the
     * node under a turn in flight would send the customer the next step and
     * then the bot's reply to a question that is no longer being asked.
     *
     * Returns false when the lock is held, so the job comes back.
     */
    public function takeAiToolsPaymentBranch(FlowPayment $payment): bool
    {
        $flowState = $payment->flow_state_id ? FlowState::find($payment->flow_state_id) : null;
        $nodeId = (int) $payment->flow_node_id;

        if (! $flowState || $flowState->status !== FlowStateStatus::Running || (int) $flowState->current_node_id !== $nodeId) {
            return true;
        }

        $conversation = $flowState->conversation;

        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            // An agent took the conversation: the payment and the stock are
            // recorded, the automation is not replayed over them.
            return true;
        }

        $lock = Cache::lock($this->aiTurnLockKey($conversation->id), self::AI_TURN_LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $flowState->refresh();
            $node = FlowNode::find($nodeId);

            if ($flowState->status !== FlowStateStatus::Running
                || (int) $flowState->current_node_id !== $nodeId
                || ! $node
                || $node->type !== NodeType::AiTools) {
                return true;
            }

            // Only the newest charge of the order decides: an older one
            // expiring after a newer one was issued must not send the customer
            // down "payment failed" while they are paying the new code.
            $order = $payment->order;
            $latest = $order?->payments()->first();

            if (! $order || ($latest && $latest->id !== $payment->id)) {
                return true;
            }

            $paid = $payment->status === FlowPaymentStatus::Paid;
            $branch = $paid ? AiToolNodes::BRANCH_PAID : AiToolNodes::BRANCH_PAYMENT_FAILED;

            $this->storePaymentVariables($flowState, $payment);
            $this->storeOrderVariables($flowState, $order->refresh());

            $edge = $node->outgoingEdges()->where('condition_value', $branch)->first();

            if (! $edge) {
                // Unwired: the AI carries on. It learns of the payment from the
                // note in the thread on its next turn — nothing to send now.
                Log::info('FlowExecutor: cart payment settled, no step drawn for it — the AI carries on', [
                    'flow_payment_id' => $payment->id,
                    'branch' => $branch,
                ]);

                return true;
            }

            // Leaving the AI: the indicators it may have up come down, and the
            // conversation goes back to the queue the next step expects.
            $this->clearAiHoldingMessage($conversation);
            AiTypingPresence::stop($conversation);
            LiveActivity::idle($conversation);
            $this->releaseAiHandling($conversation);

            Log::info('FlowExecutor: cart payment settled, leaving the AI', [
                'flow_payment_id' => $payment->id,
                'conversation_id' => $conversation->id,
                'branch' => $branch,
            ]);

            $this->followEdge($flowState, $edge, ['branch' => $branch]);
        } finally {
            $lock->release();
        }

        return true;
    }

    // ──────────────────────────  Reservations  ──────────────────────────

    /**
     * Charge a reservation for what its service asks — the Payment node's
     * steps with the reservation's amount: issue, record the variables, send
     * the means to pay, arm the expiry, hold the slot until the charge's own
     * deadline.
     *
     * Called from inside the hub's run (request_reservation) or from the
     * announcement after the team accepted (announceReservationDecision), so
     * the payment bubbles go out before the model's message; both tell the
     * model they did, so it does not repeat the code.
     *
     * A charge that could not be created hands the reservation back to the
     * team (ReservationService::paymentNotCreated): the customer asked and the
     * time is held; only the money is missing.
     */
    public function chargeReservation(FlowState $flowState, FlowNode $node, Reservation $reservation): FlowPayment
    {
        $payments = new FlowPaymentService;
        $reservations = app(ReservationService::class);
        $config = AiToolNodes::paymentConfig($node->data ?? []);

        $payment = $payments->createForReservation(
            $flowState,
            $node,
            $reservation,
            $config,
            fn (string $template) => $this->interpolateVariables($template, $flowState),
        );

        if ($payment->status === FlowPaymentStatus::Failed) {
            $payments->note($payment, PaymentNodes::INFO_FAILED);
            $reservations->paymentNotCreated($reservation, (string) ($payment->failure_reason ?? 'The payment could not be created.'));

            return $payment;
        }

        $reservations->holdForPayment($reservation, $payment);
        $this->storePaymentVariables($flowState, $payment);
        $this->storeReservationVariables($flowState, $reservation->refresh());

        if ($payment->status !== FlowPaymentStatus::Pending) {
            // Settled on creation (a gateway that confirms at once). settle()
            // only moves a pending row, so the reservation is brought along here.
            $payments->note($payment, $payment->status === FlowPaymentStatus::Paid ? PaymentNodes::INFO_PAID : PaymentNodes::INFO_FAILED);
            $reservations->syncFromPayment($payment);

            return $payment;
        }

        $this->sendPaymentMessages($flowState, $node, $payment, $config);
        $payments->note($payment, PaymentNodes::INFO_CREATED);

        if ($payment->expires_at) {
            ExpireFlowPayment::dispatch($payment->id)->delay($payment->expires_at->copy()->addSeconds(30));
        }

        Log::info('FlowExecutor: AI charged a reservation', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'reservation_id' => $reservation->id,
            'flow_payment_id' => $payment->id,
        ]);

        return $payment;
    }

    /**
     * Something the customer is waiting to hear about their reservation
     * happened — the team answered it, or its payment arrived or ran out: the
     * AI tells them, and a confirmation takes the node's "Reservation
     * confirmed" output.
     *
     * Only while the AI still holds the conversation — the flow parked on the
     * node that took the reservation, and nobody has taken the thread.
     * Otherwise nobody is sent anything: the AI does not speak over a person,
     * and the reservation tells the operator to reply (`notify_status =
     * operator` with why). A reservation the team accepted that should now be
     * charged is then confirmed unpaid instead — the charge can only travel in
     * the AI's conversation, and the money becomes the team's to collect.
     *
     * Returns false when an AI turn holds the conversation, so the job comes
     * back once it is done. Nothing is ever sent before that check.
     */
    public function announceReservationDecision(int $reservationId, string $action): bool
    {
        $reservation = Reservation::with(['conversation', 'tenant', 'latestPayment'])->find($reservationId);

        if (! $reservation || $reservation->notify_status !== Reservation::NOTIFY_QUEUED) {
            return true;
        }

        $reservations = app(ReservationService::class);
        $handOver = function (string $reason) use ($reservation, $reservations): bool {
            if ($reservation->status === ReservationStatus::AwaitingPayment && ! $reservation->latestPayment) {
                $reservations->paymentNotCreated($reservation, 'The AI no longer holds the conversation, so the payment was not sent. Collect it from the customer.');
            }

            $reservations->markNotified($reservation, Reservation::NOTIFY_OPERATOR, $reason);

            Log::info('FlowExecutor: reservation update left to the operator', [
                'reservation_id' => $reservation->id,
                'reason' => $reason,
            ]);

            return true;
        };

        $conversation = $reservation->conversation;

        if (! $conversation) {
            return $handOver('no_conversation');
        }

        if (! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return $handOver('conversation_with_human');
        }

        $flowState = FlowState::where('conversation_id', $conversation->id)
            ->where('status', FlowStateStatus::Running)
            ->latest('id')
            ->first();
        $node = $flowState?->currentNode;

        if (! $flowState || ! $node || $node->id !== (int) $reservation->flow_node_id || ! $node->type->isAiAgent()) {
            return $handOver('flow_moved');
        }

        // A free-form message after the window closes is accepted by WhatsApp
        // and then fails — the thread would show an answer nobody received.
        if (! MessagingWindow::isOpen($conversation)) {
            return $handOver('window_closed');
        }

        $agent = AiHubAgent::find(($node->data ?? [])['ai_hub_agent_id'] ?? null);

        if (! $agent) {
            return $handOver('ai_failed');
        }

        $lock = Cache::lock($this->aiTurnLockKey($conversation->id), self::AI_TURN_LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $flowState->refresh();
            $reservation->refresh();

            if ($reservation->notify_status !== Reservation::NOTIFY_QUEUED) {
                return true;
            }

            if ((int) $flowState->current_node_id !== $node->id || $flowState->status !== FlowStateStatus::Running) {
                return $handOver('flow_moved');
            }

            if (! $this->stillWithTheFlow($conversation)) {
                return $handOver('conversation_with_human');
            }

            // The team accepted a reservation that asks for money: the charge
            // goes out first, so the AI can say it was sent.
            $payment = null;

            if ($action === ReservationService::ACTION_CONFIRM && $reservation->status === ReservationStatus::AwaitingPayment) {
                $payment = $reservation->latestPayment;

                if (! $payment || $payment->status !== FlowPaymentStatus::Pending) {
                    $payment = $this->chargeReservation($flowState, $node, $reservation);
                    $reservation->refresh();
                }
            }

            LiveActivity::aiThinking($conversation, $node);

            $run = $this->aiAgentHubService->runAgent(
                $agent,
                $conversation,
                ReservationAnnouncement::prompt($reservation, $action, $payment?->status === FlowPaymentStatus::Pending ? $payment : null),
                $flowState->id,
                $node->id,
                metadata: ['purpose' => 'reservation_update', 'reservationId' => $reservation->id],
            );

            if (! $this->stillWithTheFlow($conversation) || ! empty(($run->metadata ?? [])['responseSuppressed'])) {
                return $handOver('conversation_with_human');
            }

            $text = trim((string) $run->output_message);

            if ($text === '') {
                return $handOver('ai_failed');
            }

            $message = $this->messageService->sendMessage($conversation, ['message' => $text]);

            if (! $message) {
                return $handOver('ai_failed');
            }

            $this->stampAiMessage($message, $flowState, $agent, $run, ['reservation_update' => $reservation->id]);
            $run->update(['message_id' => $message->id]);
            $reservations->markNotified($reservation, Reservation::NOTIFY_SENT);
            $this->storeReservationVariables($flowState, $reservation);

            // A handoff the hub detected on our own synthetic prompt is not the
            // customer asking for anything — they have not said a word.
            if ($run->handoff_triggered) {
                Log::info('FlowExecutor: reservation update ignored a hub handoff signal', [
                    'reservation_id' => $reservation->id,
                    'run_id' => $run->id,
                ]);
            }

            Log::info('FlowExecutor: AI told the customer about their reservation', [
                'reservation_id' => $reservation->id,
                'conversation_id' => $conversation->id,
                'action' => $action,
                'run_id' => $run->id,
            ]);

            if ($reservation->status === ReservationStatus::Confirmed) {
                $this->followReservationConfirmedEdge($flowState->refresh(), $node, $conversation, $reservation);
            }
        } catch (\Throwable $th) {
            Log::warning('FlowExecutor: AI could not tell the customer about their reservation', [
                'reservation_id' => $reservation->id,
                'conversation_id' => $conversation->id,
                'error' => $th->getMessage(),
            ]);

            return $handOver('ai_failed');
        } finally {
            LiveActivity::idle($conversation);
            $lock->release();
        }

        return true;
    }

    /**
     * A reservation confirmed during an AI turn (the calendar had room and
     * the service confirms by itself, or the customer took the offered time):
     * take the node's "Reservation confirmed" output, once the turn has sent
     * its reply.
     *
     * Returns false while the turn still holds the conversation.
     */
    public function takeReservationConfirmedBranch(int $reservationId): bool
    {
        $reservation = Reservation::find($reservationId);

        if (! $reservation || $reservation->status !== ReservationStatus::Confirmed || ! $reservation->conversation_id) {
            return true;
        }

        $flowState = FlowState::where('conversation_id', $reservation->conversation_id)
            ->where('status', FlowStateStatus::Running)
            ->latest('id')
            ->first();

        if (! $flowState || (int) $flowState->current_node_id !== (int) $reservation->flow_node_id) {
            return true;
        }

        $conversation = $flowState->conversation;

        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return true;
        }

        $lock = Cache::lock($this->aiTurnLockKey($conversation->id), self::AI_TURN_LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $flowState->refresh();
            $node = FlowNode::find($reservation->flow_node_id);

            if ($flowState->status !== FlowStateStatus::Running
                || (int) $flowState->current_node_id !== (int) $reservation->flow_node_id
                || ! $node
                || $node->type !== NodeType::AiTools) {
                return true;
            }

            $this->followReservationConfirmedEdge($flowState, $node, $conversation, $reservation->refresh());
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Leave the AI node through "Reservation confirmed", when the author drew
     * that step. Unwired, the AI simply carries on. The caller holds the turn
     * lock.
     */
    protected function followReservationConfirmedEdge(FlowState $flowState, FlowNode $node, Conversation $conversation, Reservation $reservation): void
    {
        if ($node->type !== NodeType::AiTools || $reservation->status !== ReservationStatus::Confirmed) {
            return;
        }

        $edge = $node->outgoingEdges()->where('condition_value', AiToolNodes::BRANCH_RESERVATION_CONFIRMED)->first();

        if (! $edge) {
            return;
        }

        $this->storeReservationVariables($flowState, $reservation);

        $this->clearAiHoldingMessage($conversation);
        AiTypingPresence::stop($conversation);
        LiveActivity::idle($conversation);
        $this->releaseAiHandling($conversation);

        Log::info('FlowExecutor: reservation confirmed, leaving the AI', [
            'reservation_id' => $reservation->id,
            'conversation_id' => $conversation->id,
        ]);

        $this->followEdge($flowState, $edge, ['branch' => AiToolNodes::BRANCH_RESERVATION_CONFIRMED]);
    }

    /**
     * The reservation as flow variables, for the steps after "Reservation
     * confirmed": a message that says "see you on {{reservation_date}} at
     * {{reservation_time}}". The date is written out in the workspace's
     * language, because it is read by the customer.
     */
    public function storeReservationVariables(FlowState $flowState, Reservation $reservation): void
    {
        $tenant = $reservation->tenant;
        $locale = (string) ($tenant?->market?->default_locale ?? config('app.locale', 'en'));
        $start = $reservation->localStart($reservation->timezone())->locale($locale);

        $flowState->update(['state_data' => array_merge($flowState->state_data ?? [], [
            'reservation_id' => $reservation->id,
            'reservation_code' => $reservation->code,
            'reservation_service' => $reservation->service_name,
            'reservation_date' => $start->translatedFormat('l, j F Y'),
            'reservation_time' => $start->format('H:i'),
            'reservation_party_size' => (int) $reservation->party_size,
            'reservation_status' => $reservation->status->value,
            'reservation_amount' => $reservation->amount_due_cents > 0 ? $reservation->formattedAmountDue() : null,
        ])]);
    }

    /**
     * The order as flow variables, for the steps after `paid`: a message that
     * says {{order_total}}, an invoice for {{order_items}}.
     */
    protected function storeOrderVariables(FlowState $flowState, Order $order): void
    {
        $order->loadMissing('items');

        $flowState->update(['state_data' => array_merge($flowState->state_data ?? [], [
            'order_id' => $order->id,
            'order_total' => $order->formattedTotal(),
            'order_items' => $order->itemsSummary(),
            'order_status' => $order->status->value,
        ])]);
    }

    // ──────────────────────────────  Invoice  ──────────────────────────────

    /**
     * Execute an Invoice node — ask for a nota fiscal and wait for the
     * authority to authorize it.
     *
     * The request goes to the workspace's own issuing platform, its details
     * become flow variables, and the flow parks here. What moves it on is the
     * authorization, not the customer: FlowInvoiceService settles the invoice
     * (webhook, deadline job or sweep) and calls resumeFromInvoice(), which
     * sends the document and takes `issued` — or takes `failed`.
     *
     * Nothing is sent to the customer before the authorization: a document
     * that may still be rejected is not something to hand them.
     */
    protected function executeInvoiceNode(FlowState $flowState, FlowNode $node): void
    {
        if ($this->pendingInvoiceId($flowState, $node) !== null) {
            // Already waiting on an invoice from this visit to the node. A
            // second fiscal document for the same step is a tax record
            // somebody has to cancel by hand.
            return;
        }

        $invoices = new FlowInvoiceService;

        try {
            $invoice = $invoices->createForNode(
                $flowState,
                $node,
                fn (string $template) => $this->interpolateVariables($template, $flowState),
            );
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Invoice node failed before an invoice was requested', [
                'node_id' => $node->id,
                'conversation_id' => $flowState->conversation_id,
                'error' => $th->getMessage(),
            ]);

            $this->storeInvoiceVariables($flowState, null, 'Não foi possível solicitar a nota fiscal.');
            $this->moveToNextNodeByBranch($flowState, $node, InvoiceNodes::BRANCH_FAILED);

            return;
        }

        $this->storeInvoiceVariables($flowState, $invoice);

        if ($invoice->status !== FlowInvoiceStatus::Processing) {
            $issued = $invoice->status === FlowInvoiceStatus::Issued;

            $invoices->note($invoice, $issued ? InvoiceNodes::INFO_ISSUED : InvoiceNodes::INFO_FAILED);

            if ($issued) {
                $this->sendInvoiceMessages($flowState, $node, $invoice);
            }

            $this->moveToNextNodeByBranch($flowState, $node, $issued ? InvoiceNodes::BRANCH_ISSUED : InvoiceNodes::BRANCH_FAILED);

            return;
        }

        $stateData = $flowState->state_data ?? [];
        $stateData[InvoiceNodes::stateKey($node->id)] = $invoice->id;
        $flowState->update(['state_data' => $stateData]);

        $invoices->note($invoice, InvoiceNodes::INFO_REQUESTED);

        if ($invoice->wait_until) {
            ReleaseFlowInvoice::dispatch($invoice->id)->delay($invoice->wait_until->copy()->addSeconds(30));
        }

        LiveActivity::flowInvoice(
            $flowState->conversation,
            $node,
            $invoice->amount_cents,
            $invoice->currency,
            $invoice->provider?->value,
            $invoice->wait_until,
        );

        Log::info('FlowExecutor: Invoice requested, waiting for the authorization', [
            'node_id' => $node->id,
            'conversation_id' => $flowState->conversation_id,
            'flow_invoice_id' => $invoice->id,
            'provider' => $invoice->provider?->value,
        ]);
    }

    /**
     * An invoice this flow asked for settled — or the flow stopped waiting for
     * it (`$released`) — so take the matching branch.
     *
     * Called by FlowInvoiceService once. Every early return is a flow that
     * stopped waiting in the meantime; the invoice is still recorded and noted.
     */
    public function resumeFromInvoice(FlowInvoice $invoice, bool $released = false): void
    {
        $nodeId = (int) $invoice->flow_node_id;
        $flowState = $invoice->flow_state_id ? FlowState::find($invoice->flow_state_id) : null;

        if (! $flowState || $nodeId <= 0 || $flowState->status !== FlowStateStatus::Running || (int) $flowState->current_node_id !== $nodeId) {
            Log::info('FlowExecutor: Invoice settled, but the flow is no longer waiting on it', [
                'flow_invoice_id' => $invoice->id,
                'flow_state_id' => $invoice->flow_state_id,
            ]);

            return;
        }

        $key = InvoiceNodes::stateKey($nodeId);

        if ((int) (($flowState->state_data ?? [])[$key] ?? 0) !== (int) $invoice->id) {
            return;
        }

        $conversation = $flowState->conversation;
        $node = FlowNode::find($nodeId);

        if (! $conversation || ! $node || $node->type !== NodeType::Invoice
            || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return;
        }

        $this->localize($flowState, $node);

        $issued = ! $released && $invoice->status === FlowInvoiceStatus::Issued;

        $stateData = $flowState->state_data ?? [];
        unset($stateData[$key]);
        $flowState->update(['state_data' => $stateData]);

        $this->storeInvoiceVariables(
            $flowState,
            $invoice,
            $released ? 'A nota fiscal ainda está em processamento na prefeitura.' : null,
        );

        LiveActivity::idle($conversation);

        Log::info('FlowExecutor: Invoice settled, resuming the flow', [
            'flow_invoice_id' => $invoice->id,
            'conversation_id' => $conversation->id,
            'status' => $invoice->status->value,
            'released' => $released,
        ]);

        if ($issued) {
            $this->sendInvoiceMessages($flowState, $node, $invoice);
        }

        $this->moveToNextNodeByBranch($flowState, $node, $issued ? InvoiceNodes::BRANCH_ISSUED : InvoiceNodes::BRANCH_FAILED);
    }

    protected function pendingInvoiceId(FlowState $flowState, FlowNode $node): ?int
    {
        $id = (int) (($flowState->state_data ?? [])[InvoiceNodes::stateKey($node->id)] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * The invoice's details as flow variables. The document links are ours and
     * signed (FlowInvoice::documentUrl()), and only exist once it is issued.
     */
    protected function storeInvoiceVariables(FlowState $flowState, ?FlowInvoice $invoice, ?string $error = null): void
    {
        $issued = $invoice !== null && $invoice->status === FlowInvoiceStatus::Issued;

        $stateData = array_merge($flowState->state_data ?? [], [
            'invoice_id' => $invoice?->reference,
            'invoice_status' => $invoice?->status->value ?? FlowInvoiceStatus::Failed->value,
            'invoice_amount' => $invoice !== null && $invoice->amount_cents > 0 ? $invoice->formattedAmount() : null,
            'invoice_number' => $invoice?->number,
            'invoice_pdf_url' => $issued ? $invoice->documentUrl('pdf') : null,
            'invoice_xml_url' => $issued ? $invoice->documentUrl('xml') : null,
            'invoice_error' => $error ?? ($issued ? null : $invoice?->failure_reason),
        ]);

        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * What the customer receives once the invoice is authorized: the node's
     * message, then the PDF as a document of its own.
     */
    protected function sendInvoiceMessages(FlowState $flowState, FlowNode $node, FlowInvoice $invoice): void
    {
        $data = $node->data ?? [];
        $text = trim((string) ($data['message'] ?? ''));
        $pdfUrl = InvoiceNodes::sendsPdf($data) ? $invoice->documentUrl('pdf') : null;

        $bubbles = [];

        if ($text !== '') {
            $bubbles[] = ['message_type' => 'text', 'body' => $text];
        }

        if ($pdfUrl) {
            $bubbles[] = ['message_type' => 'document', 'body' => '', 'attachment_url' => $pdfUrl];
        }

        foreach ($bubbles as $index => $bubble) {
            $this->sendMessageItem($flowState, $node, $bubble, $index);
        }
    }

    // ───────────────────────────────  Pixel  ───────────────────────────────

    /**
     * Execute a Pixel node — report a conversion, then move straight on.
     *
     * One queued job per selected account, and the flow never waits for any of
     * them. A pixel that refuses the event records it on its integration,
     * where somebody reviewing their ad numbers will look — not in the
     * conversation, where nothing about the customer's experience changed.
     */
    protected function executePixelNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];

        try {
            if (! PixelNodes::isConfigured($data)) {
                Log::info('FlowExecutor: Pixel node has nothing to send, skipping', [
                    'node_id' => $node->id,
                ]);
            } else {
                $conversation = $flowState->conversation;

                $integrations = Integration::forTenant((int) $conversation->connection->tenant_id)
                    ->inCategory(IntegrationCategory::Pixel)
                    ->whereIn('id', PixelNodes::integrationIds($data))
                    ->where('enabled', true)
                    ->get();

                $event = PixelNodes::buildEvent(
                    $data,
                    fn (string $template) => $this->interpolateVariables($template, $flowState),
                    $conversation->contact,
                    "fs{$flowState->id}-n{$node->id}-".Str::lower(Str::random(10)),
                );

                foreach ($integrations as $integration) {
                    SendPixelEvent::dispatch($integration->id, $event->toArray());
                }

                Log::info('FlowExecutor: Pixel event queued', [
                    'node_id' => $node->id,
                    'conversation_id' => $conversation->id,
                    'event' => $event->event,
                    'integrations' => $integrations->pluck('id')->all(),
                ]);
            }
        } catch (\Throwable $th) {
            // Tracking never costs the customer their next message.
            Log::error('FlowExecutor: Error executing pixel node', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);
        }

        $this->moveToNextNode($flowState, $node);
    }

    // ──────────────────────────────  AI media  ──────────────────────────────

    /**
     * Execute an AI media node — ask the hub for an image, an audio or a video.
     *
     * Only the asking happens here. Generation takes seconds for a picture and
     * minutes for a video, so the node parks and GenerateFlowMedia carries it:
     * start, look again, and when the file is home, send it and move on.
     *
     * An image node with several instructions asks for all of them at once,
     * each carried by its own chain of GenerateFlowMedia steps. Every row is
     * written, and the node parked on all of them, before the first step is
     * dispatched: on a sync queue that step runs inside this call, and it has
     * to find the others already there.
     */
    protected function executeAiMediaNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $tenantId = (int) $conversation->connection->tenant_id;

        $credential = AiMediaNodes::isConfigured($data)
            ? AiHubProviderCredential::find(AiMediaNodes::credentialId($data))
            : null;

        $reason = match (true) {
            ! config('ai.media.enabled') => 'disabled',
            ! $credential || (int) $credential->aiHubTenant?->tenant_id !== $tenantId => 'not_configured',
            default => null,
        };

        if ($reason !== null) {
            Log::info('FlowExecutor: AI media node cannot run, leaving through failed', [
                'node_id' => $node->id,
                'reason' => $reason,
            ]);

            $total = max(1, count(AiMediaNodes::items($data)));

            $this->finishAiMediaNode($flowState, $node, [
                'type' => AiMediaNodes::type($data),
                'urls' => [],
                'failed' => $total,
                'total' => $total,
                'reason' => $reason,
            ]);

            return;
        }

        $this->sendReceiptText($flowState, (string) ($data['wait_message'] ?? ''));

        $type = AiMediaNodes::type($data);
        $request = [
            'options' => AiMediaNodes::options($data, $conversation->connection->channel->voiceReplyFormat()),
            'reference_urls' => array_map(
                fn (string $url) => $this->interpolateVariables($url, $flowState),
                AiMediaNodes::referenceUrls($data),
            ),
            'use_customer_image' => AiMediaNodes::usesCustomerImage($data),
        ];

        $ids = [];

        foreach (AiMediaNodes::items($data) as $position => $item) {
            $ids[] = AiMediaGeneration::create([
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'flow_state_id' => $flowState->id,
                'flow_node_id' => $node->id,
                'ai_hub_provider_credential_id' => $credential->id,
                'external_id' => 'pingly-mg-'.Str::lower((string) Str::ulid()),
                'type' => $type,
                'status' => AiMediaGeneration::STATUS_PENDING,
                'provider' => $credential->provider,
                'model' => trim((string) ($data['model'] ?? '')) ?: null,
                'prompt' => Str::limit($this->interpolateVariables($item['prompt'], $flowState), AiMediaNodes::MAX_PROMPT_LENGTH, ''),
                // The caption travels with its file, so an edit to the node
                // while the pictures are being made cannot pair one picture
                // with another's words.
                'request' => $request + ['caption' => $item['caption'], 'position' => $position],
            ])->id;
        }

        $stateData = $flowState->state_data ?? [];
        $stateData[AiMediaNodes::stateKey($node->id)] = ['ids' => $ids, 'next' => 0, 'send_failed' => []];
        $flowState->update(['state_data' => $stateData]);

        LiveActivity::aiMediaGenerating($conversation, $node, $type, 0, count($ids));

        foreach ($ids as $id) {
            GenerateFlowMedia::dispatch($id);
        }
    }

    /**
     * One step of a generation. Called by GenerateFlowMedia.
     */
    public function runAiMedia(int $generationId): void
    {
        $generation = AiMediaGeneration::find($generationId);

        if (! $generation) {
            return;
        }

        $flowState = FlowState::find($generation->flow_state_id);
        $node = $flowState ? FlowNode::find($generation->flow_node_id) : null;

        if ($flowState) {
            $this->localize($flowState, $node);
        }

        // The flow left this node, or somebody took the conversation. Nothing
        // more is asked of the hub, and nothing is sent over a person.
        if (! $node
            || $node->type !== NodeType::AiMedia
            || $flowState->status !== FlowStateStatus::Running
            || $flowState->current_node_id !== $node->id
            || ! in_array($generation->id, AiMediaNodes::parked(($flowState->state_data ?? [])[AiMediaNodes::stateKey($node->id)] ?? null)['ids'], true)
            || ! $this->stillWithTheFlow($flowState->conversation)) {
            return;
        }

        // Already finished — this step is a retry of the delivery, queued when
        // another of the node's files held the lock.
        if ($generation->isTerminal()) {
            $this->deliverAiMedia($flowState, $node, $generation->id);

            return;
        }

        $generator = new AiMediaGenerator;
        $pollSeconds = max(1, (int) config('ai.media.poll_seconds', 4));
        $maxPolls = (int) ceil(((int) config("ai.media.deadline_seconds.{$generation->type}", 180)) / $pollSeconds);
        $again = function () use ($generation, $generator, $pollSeconds, $maxPolls): bool {
            if ($generation->polls >= $maxPolls) {
                $generator->fail($generation, 'timeout');

                return false;
            }

            $generation->increment('polls');
            GenerateFlowMedia::dispatch($generation->id)->delay(now()->addSeconds($pollSeconds));

            return true;
        };

        if (! $generation->hub_generation_id) {
            $references = $this->aiMediaReferences($generation, $flowState->conversation);

            if ($references === null) {
                // The customer's photo is still downloading.
                if ($again()) {
                    return;
                }
            } elseif ($references === false) {
                $generator->fail($generation, 'no_reference');
            } else {
                $generator->start($generation, $references);
            }
        } else {
            $generator->refresh($generation);
        }

        $generation->refresh();

        if (! $generation->isTerminal() && $again()) {
            return;
        }

        $this->deliverAiMedia($flowState, $node, $generation->id);
    }

    /**
     * The pictures the model works from: the customer's latest photo when the
     * node asks for it, then the author's own references.
     *
     * @return list<array{url: string, name?: string}>|null|false null while
     *                                                            the customer's photo is still being downloaded, false when the
     *                                                            node needs one and there is none
     */
    protected function aiMediaReferences(AiMediaGeneration $generation, Conversation $conversation): array|null|false
    {
        $request = $generation->request ?? [];
        $images = [];

        if ($request['use_customer_image'] ?? false) {
            $photo = Message::where('conversation_id', $conversation->id)
                ->where('sender_type', SenderType::Incoming)
                ->whereIn('message_type', [MessageType::Image, MessageType::Document])
                ->orderByDesc('id')
                ->first();

            if ($photo && $photo->attachment_status === AttachmentStatus::Pending) {
                return null;
            }

            $attachment = $photo ? AiAttachments::forMessage($photo) : null;

            if (($attachment['type'] ?? null) !== 'image') {
                return false;
            }

            $images[] = array_filter(['url' => $attachment['url'], 'name' => $attachment['name'] ?? null]);
        }

        foreach ($request['reference_urls'] ?? [] as $url) {
            if (is_string($url) && str_starts_with($url, 'https://')) {
                $images[] = ['url' => $url];
            }
        }

        return $images;
    }

    /**
     * Send what is ready, in the author's order, and leave once every file is
     * accounted for.
     *
     * Each of the node's files is carried by its own job chain, and any of
     * them may finish first. A file is sent only once every file before it has
     * finished (sent or failed), so the customer receives them in the order the
     * author wrote them — and whichever chain finishes last leaves the node.
     * The lock is what makes "last" mean one chain: two files finishing in the
     * same second would otherwise both read "everything is done" and take the
     * branch twice.
     *
     * A chain that cannot take the lock looks again shortly instead of waiting
     * on it: the holder may already have read this file as unfinished, and a
     * worker blocked on a lock is a worker not polling anyone else's file.
     */
    protected function deliverAiMedia(FlowState $flowState, FlowNode $node, int $generationId): void
    {
        // Held through the sends, so it must outlast the job doing them.
        $lock = Cache::lock("ai-media:{$flowState->id}:{$node->id}", ApiwaySendHttp::JOB_TIMEOUT);

        if (! $lock->get()) {
            GenerateFlowMedia::dispatch($generationId)->delay(now()->addSeconds(3));

            return;
        }

        $outcome = null;

        try {
            $flowState = $flowState->fresh();
            $key = AiMediaNodes::stateKey($node->id);
            $stateData = $flowState?->state_data ?? [];

            if (! $flowState
                || $flowState->status !== FlowStateStatus::Running
                || $flowState->current_node_id !== $node->id
                || ! array_key_exists($key, $stateData)) {
                return;
            }

            $data = $node->data ?? [];
            $parked = AiMediaNodes::parked($stateData[$key]);
            $generations = AiMediaGeneration::whereIn('id', $parked['ids'])->get()->keyBy('id');
            $next = $parked['next'];
            $sendFailed = $parked['send_failed'];
            $total = count($parked['ids']);

            while ($next < $total) {
                $generation = $generations->get($parked['ids'][$next]);

                if ($generation && ! $generation->isTerminal()) {
                    break;
                }

                if ($generation?->status === AiMediaGeneration::STATUS_COMPLETED && $generation->path
                    && AiMediaNodes::sendsToCustomer($data)
                    && ! $this->sendAiMediaFile($flowState, $node, $generation)) {
                    $sendFailed[] = $generation->id;
                }

                $next++;
            }

            if ($next < $total) {
                $stateData[$key] = ['ids' => $parked['ids'], 'next' => $next, 'send_failed' => $sendFailed];
                $flowState->update(['state_data' => $stateData]);

                LiveActivity::aiMediaGenerating(
                    $flowState->conversation,
                    $node,
                    AiMediaNodes::type($data),
                    $generations->filter(fn (AiMediaGeneration $g) => $g->isTerminal())->count(),
                    $total,
                );

                return;
            }

            // Every file is accounted for. Unparked while the lock is held, so
            // no other chain can reach this point after it.
            unset($stateData[$key]);
            $flowState->update(['state_data' => $stateData]);

            $outcome = $this->aiMediaOutcome($data, $parked['ids'], $generations, $sendFailed);
        } finally {
            $lock->release();
        }

        if ($outcome !== null) {
            $this->finishAiMediaNode($flowState, $node, $outcome);
        }
    }

    /**
     * Send one generated file to the customer, with the caption written for it.
     */
    protected function sendAiMediaFile(FlowState $flowState, FlowNode $node, AiMediaGeneration $generation): bool
    {
        $data = $node->data ?? [];
        $request = $generation->request ?? [];
        $asSticker = $generation->type === 'image' && AiMediaNodes::sendsAsSticker($data);

        try {
            $message = $this->sendByMessageType($flowState->conversation, $asSticker ? [
                'message_type' => 'sticker',
                'attachment_url' => MediaStorage::publishedUrl($generation->path),
            ] : [
                'message_type' => $generation->type,
                'attachment_url' => MediaStorage::publishedUrl($generation->path),
                // A generation from before captions travelled with it falls
                // back to the node's own.
                'body' => (string) ($request['caption'] ?? $data['caption'] ?? ''),
                'view_once' => (bool) ($data['view_once'] ?? false),
            ], $flowState);

            if ($message) {
                broadcast(new MessageReceived($message));

                return true;
            }
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Failed to send generated media', [
                'node_id' => $node->id,
                'ai_media_generation_id' => $generation->id,
                'error' => $th->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * What the node made, once every file is accounted for: the files that
     * reached their destination, and why the rest did not.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $ids
     * @param  \Illuminate\Support\Collection<int, AiMediaGeneration>  $generations
     * @param  list<int>  $sendFailed
     * @return array{type: string, urls: list<string>, failed: int, total: int, reason: ?string}
     */
    protected function aiMediaOutcome(array $data, array $ids, $generations, array $sendFailed): array
    {
        $urls = [];
        $reasons = [];

        foreach ($ids as $id) {
            $generation = $generations->get($id);
            $made = $generation?->status === AiMediaGeneration::STATUS_COMPLETED && $generation->path;

            if ($made && ! in_array($id, $sendFailed, true)) {
                $urls[] = MediaStorage::publishedUrl($generation->path);
            } else {
                $reasons[] = $made ? 'send_failed' : ($generation?->error_code ?: 'provider_error');
            }
        }

        return [
            'type' => (string) ($generations->first()?->type ?? AiMediaNodes::type($data)),
            'urls' => $urls,
            'failed' => count($reasons),
            'total' => count($ids),
            'reason' => $reasons[0] ?? null,
        ];
    }

    /**
     * Write what the node made into the flow's variables and take a branch.
     *
     * GENERATED only when every file made it. When some did, they have
     * already been sent, and the flow still leaves through FAILED: the author's
     * failure path is where a person picks up what is missing.
     *
     * @param  array{type: string, urls: list<string>, failed: int, total: int, reason: ?string}  $outcome
     */
    protected function finishAiMediaNode(FlowState $flowState, FlowNode $node, array $outcome): void
    {
        $conversation = $flowState->conversation;
        $generated = $outcome['failed'] === 0 && $outcome['urls'] !== [];

        $stateData = $flowState->fresh()->state_data ?? [];
        unset($stateData[AiMediaNodes::stateKey($node->id)]);
        $stateData['ai_media_url'] = (string) ($outcome['urls'][0] ?? '');
        $stateData['ai_media_urls'] = implode("\n", $outcome['urls']);
        $stateData['ai_media_count'] = count($outcome['urls']);
        $stateData['ai_media_failed_count'] = $outcome['failed'];
        $stateData['ai_media_type'] = $outcome['type'];
        $stateData['ai_media_status'] = $generated ? 'generated' : 'failed';
        $stateData['ai_media_error'] = $generated ? '' : (string) $outcome['reason'];
        $flowState->update(['state_data' => $stateData]);

        LiveActivity::idle($conversation);

        if (! $generated) {
            $reason = (string) $outcome['reason'];

            if ($outcome['total'] > 1) {
                SystemMessage::info(
                    $conversation,
                    "{$outcome['failed']} of {$outcome['total']} AI images were not generated ({$reason}).",
                    'flow_ai_media_failed_some',
                    [
                        'media_reason' => $reason,
                        'media_type' => $outcome['type'],
                        'failed' => $outcome['failed'],
                        'total' => $outcome['total'],
                    ],
                );
            } else {
                SystemMessage::info(
                    $conversation,
                    'AI media was not generated'.($reason !== '' ? " ({$reason})." : '.'),
                    'flow_ai_media_failed',
                    ['media_reason' => $reason, 'media_type' => $outcome['type']],
                );
            }
        }

        $edge = $node->outgoingEdges()
            ->where('condition_value', $generated ? AiMediaNodes::BRANCH_GENERATED : AiMediaNodes::BRANCH_FAILED)
            ->first();

        if (! $edge && $generated) {
            $edge = $node->outgoingEdges()->whereNull('condition_value')->first();
        }

        if (! $edge) {
            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->followEdge($flowState, $edge, ['branch' => $generated ? AiMediaNodes::BRANCH_GENERATED : AiMediaNodes::BRANCH_FAILED]);
    }

    // ───────────────────────────────  Receipt  ──────────────────────────────

    /**
     * Execute a Receipt node — ask for proof of payment and wait for the file.
     *
     * Nothing is read here. The customer's picture arrives in a later webhook,
     * its bytes later still (media is downloaded off the queue), and the model
     * call that reads it runs in CheckFlowReceipt. What this does is say what
     * is wanted and start waiting.
     */
    protected function executeReceiptNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;

        if (ReceiptNodes::agentId($data) === null) {
            // No AI chosen, so nothing here can read a file. Asking the
            // customer for one anyway would be collecting a receipt to ignore.
            Log::info('FlowExecutor: Receipt node has no AI agent, leaving through rejected', [
                'node_id' => $node->id,
            ]);

            $this->setReceiptVariables($flowState, 'rejected', 'not_configured');
            $this->leaveReceiptNode($flowState, $node, ReceiptNodes::BRANCH_REJECTED, 'not_configured');

            return;
        }

        if (trim((string) ($data['message'] ?? '')) !== '') {
            try {
                $message = $this->sendByMessageType($conversation, ['message_type' => 'text', 'body' => $data['message']], $flowState);
            } catch (\Throwable $th) {
                $message = null;

                Log::error('FlowExecutor: Error sending the receipt request', [
                    'node_id' => $node->id,
                    'error' => $th->getMessage(),
                ]);
            }

            if (! $message) {
                // Not parked: the customer never saw the request, so their next
                // message runs the node again.
                return;
            }

            broadcast(new MessageReceived($message));
        }

        $this->parkReceiptNode($flowState, $node, 0);
    }

    /**
     * Start (or restart) waiting for a file. The watermark keeps whatever led
     * here — including a receipt that was just turned down — from being read
     * as the next attempt.
     */
    protected function parkReceiptNode(FlowState $flowState, FlowNode $node, int $attempts): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;

        $stateData = $flowState->state_data ?? [];
        $stateData[ReceiptNodes::stateKey($node->id)] = [
            'watermark' => (int) Message::where('conversation_id', $conversation->id)->max('id'),
            'attempts' => $attempts,
            'checking' => null,
            'reminded' => false,
        ];

        $seconds = ReceiptNodes::timeoutSeconds($data);
        $timeoutKey = ReceiptNodes::timeoutKey($node->id);
        unset($stateData[$timeoutKey]);

        if ($seconds > 0) {
            $stateData[$timeoutKey] = (string) Str::uuid();
        }

        $flowState->update(['state_data' => $stateData]);

        if ($seconds > 0) {
            RunFlowReceiptTimeout::dispatch($flowState->id, $node->id, $stateData[$timeoutKey])
                ->delay(now()->addSeconds($seconds));
        }

        LiveActivity::flowAwaiting($conversation, $node, $seconds, ['receipt' => true]);
    }

    /**
     * Something arrived while the node waited.
     *
     * A picture or a document is taken as the receipt and handed to the
     * check. Words are not an attempt — "já paguei" is somebody about to send
     * the file, not a bad file — so they get the request once more and nothing
     * else.
     */
    protected function receiveReceiptInput(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $stateData = $flowState->state_data ?? [];
        $key = ReceiptNodes::stateKey($node->id);
        $waiting = is_array($stateData[$key] ?? null) ? $stateData[$key] : [];

        // A file is being read. Whatever is said meanwhile waits for the
        // verdict — unless the check has been gone so long it must have died.
        if (($waiting['checking'] ?? null) !== null && (int) ($waiting['checking_at'] ?? 0) > now()->subMinutes(5)->timestamp) {
            return;
        }

        $latest = Message::where('conversation_id', $conversation->id)
            ->where('id', '>', (int) ($waiting['watermark'] ?? 0))
            ->where('sender_type', SenderType::Incoming)
            ->where('message_type', '!=', MessageType::Info)
            ->exceptExternalAutomation()
            ->exceptIncidentHandled()
            ->orderByDesc('id')
            ->first();

        if (! $latest) {
            return;
        }

        if (in_array($latest->message_type, [MessageType::Image, MessageType::Document], true)) {
            $waiting['checking'] = $latest->id;
            $waiting['checking_at'] = now()->timestamp;
            $stateData[$key] = $waiting;

            // The customer answered, so the silence the clock was timing
            // never happened.
            unset($stateData[ReceiptNodes::timeoutKey($node->id)]);
            $flowState->update(['state_data' => $stateData]);

            LiveActivity::aiThinking($conversation, $node);

            // Still downloading: DownloadInboundMedia calls resumeAfterMedia()
            // when the file lands, and that starts the check.
            if ($latest->attachment_status !== AttachmentStatus::Pending) {
                CheckFlowReceipt::dispatch($flowState->id, $node->id, $latest->id);
            }

            return;
        }

        if (($waiting['reminded'] ?? false) || trim((string) ($data['message'] ?? '')) === '') {
            return;
        }

        $waiting['reminded'] = true;
        $stateData[$key] = $waiting;
        $flowState->update(['state_data' => $stateData]);

        $this->sendReceiptText($flowState, (string) $data['message']);
    }

    /**
     * Read the file and decide. Called by CheckFlowReceipt.
     */
    public function runReceiptCheck(int $flowStateId, int $nodeId, int $messageId): void
    {
        $flowState = FlowState::find($flowStateId);
        $node = $flowState ? $this->parkedReceiptNode($flowState, $nodeId) : null;

        if (! $node) {
            return;
        }

        $key = ReceiptNodes::stateKey($nodeId);
        $waiting = ($flowState->state_data ?? [])[$key] ?? null;

        if (! is_array($waiting) || (int) ($waiting['checking'] ?? 0) !== $messageId) {
            return;
        }

        $lock = Cache::lock("flow-receipt:{$flowStateId}:{$messageId}", 300);

        if (! $lock->get()) {
            return;
        }

        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $message = Message::find($messageId);
        $tenantId = (int) $conversation->connection->tenant_id;

        $reason = null;
        $reading = null;
        $fileHash = null;

        try {
            $agent = AiHubAgent::find(ReceiptNodes::agentId($data));

            if (! $agent || (int) $agent->aiHubTenant?->tenant_id !== $tenantId) {
                $reason = 'not_configured';
            } elseif (! $message || ! $message->attachment) {
                $reason = 'unreadable';
            } else {
                $fileHash = $this->receiptFileHash($message);

                // The same file again — here or in another conversation — is
                // turned down before anything is spent reading it.
                if ($fileHash !== null && $this->receiptAlreadyUsed($tenantId, 'file_hash', $fileHash)) {
                    $reason = 'duplicate';
                } else {
                    $reading = (new AiReceiptReader($this->aiAgentHubService))->read(
                        $agent,
                        $conversation,
                        $message,
                        trim($this->interpolateVariables((string) ($data['expected_recipient'] ?? ''), $flowState)) ?: null,
                        $flowState->id,
                        $node->id,
                    );

                    $reason = $this->judgeReceipt($reading, $data, $flowState, $tenantId);
                }
            }
        } catch (\Throwable $th) {
            // Out of balance, the hub down, an answer that was not the format
            // asked for. Not the customer's doing, so it is not counted
            // against them: the flow leaves through `rejected` with the reason
            // on the thread for whoever picks it up.
            Log::error('FlowExecutor: Receipt check failed', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'message_id' => $messageId,
                'error' => $th->getMessage(),
            ]);

            $reason = 'ai_unavailable';
        }

        // Somebody took the conversation while the model was reading. The
        // receipt is still recorded; the flow does not speak over them.
        $stillOurs = $this->stillWithTheFlow($conversation);
        $approved = $reason === null;
        $currency = $reading['currency'] ?? null ?: (Tenant::find($tenantId)?->currency() ?? 'BRL');

        $receipt = FlowReceipt::create([
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'flow_id' => $flowState->flow_id,
            'flow_node_id' => $node->id,
            'message_id' => $messageId,
            'ai_hub_run_id' => $reading['run_id'] ?? null,
            'status' => $approved ? FlowReceipt::STATUS_APPROVED : FlowReceipt::STATUS_REJECTED,
            'reason' => $reason,
            'amount_cents' => $reading['amount_cents'] ?? null,
            'currency' => $currency,
            'payer' => $reading['payer'] ?? null,
            'recipient' => $reading['recipient'] ?? null,
            'paid_on' => $reading['paid_on'] ?? null,
            'transaction_id' => $reading['transaction_id'] ?? null,
            'file_hash' => $fileHash,
            'result' => $reading['raw'] ?? null,
        ]);

        SalesLedger::fromReceipt($receipt);

        if ($approved) {
            // A sale, whatever the flow does next — even if a person took the
            // conversation while the AI was reading.
            WhatsappAlerts::receiptApproved($conversation, (int) $receipt->amount_cents, $currency);
        }

        $flowState->refresh();
        $this->setReceiptVariables($flowState, $approved ? 'approved' : 'rejected', $reason, $reading);

        LiveActivity::idle($conversation);

        if (! $stillOurs) {
            return;
        }

        if ($approved) {
            SystemMessage::info(
                $conversation,
                'Payment receipt accepted: '.ReceiptNodes::displayAmount((int) $receipt->amount_cents).' '.$currency.'.',
                'flow_receipt_approved',
                ['amount_cents' => (int) $receipt->amount_cents, 'currency' => $currency],
            );

            $this->sendReceiptPurchaseEvent($flowState, $node, $receipt);
            $this->leaveReceiptNode($flowState, $node, ReceiptNodes::BRANCH_APPROVED, null);

            return;
        }

        $attempts = (int) ($waiting['attempts'] ?? 0) + 1;
        $final = in_array($reason, ['not_configured', 'ai_unavailable'], true) || $attempts >= ReceiptNodes::maxAttempts($data);
        $hasRejectedEdge = $node->outgoingEdges()->where('condition_value', ReceiptNodes::BRANCH_REJECTED)->exists();

        if ($final && $hasRejectedEdge) {
            $this->leaveReceiptNode($flowState, $node, ReceiptNodes::BRANCH_REJECTED, $reason);

            return;
        }

        // Another try — or no way out was drawn, and waiting beats a dead end.
        $this->sendReceiptText($flowState, (string) ($data['invalid_message'] ?? ''));
        $this->parkReceiptNode($flowState, $node, $attempts);
    }

    /**
     * Why a reading is not good enough, or null when it is.
     *
     * Decided here, from the fields, rather than asked of the model: every one
     * of these is a comparison somebody can check afterwards.
     *
     * @param  array<string, mixed>  $reading
     * @param  array<string, mixed>  $data
     */
    protected function judgeReceipt(array $reading, array $data, FlowState $flowState, int $tenantId): ?string
    {
        if (! $reading['readable']) {
            return 'unreadable';
        }

        if (! $reading['is_receipt']) {
            return 'not_a_receipt';
        }

        if (! $reading['completed']) {
            return 'not_completed';
        }

        if ($reading['amount_cents'] === null) {
            return 'amount_unreadable';
        }

        // "At least", not "exactly": somebody who rounds up or pays for two has
        // paid. A variable that resolved to nothing sets no expectation.
        $expected = trim($this->interpolateVariables((string) ($data['expected_amount'] ?? ''), $flowState));
        $expectedCents = $expected !== '' ? PaymentNodes::parseAmount($expected) : null;

        if ($expectedCents !== null && $reading['amount_cents'] < $expectedCents) {
            return 'amount_mismatch';
        }

        if (trim((string) ($data['expected_recipient'] ?? '')) !== '' && $reading['recipient_matches'] === false) {
            return 'recipient_mismatch';
        }

        if ($reading['transaction_id'] !== null && $this->receiptAlreadyUsed($tenantId, 'transaction_id', $reading['transaction_id'])) {
            return 'duplicate';
        }

        return null;
    }

    protected function receiptAlreadyUsed(int $tenantId, string $column, string $value): bool
    {
        return FlowReceipt::where('tenant_id', $tenantId)
            ->where('status', FlowReceipt::STATUS_APPROVED)
            ->where($column, $value)
            ->exists();
    }

    protected function receiptFileHash(Message $message): ?string
    {
        try {
            $bytes = MediaStorage::disk()->get($message->attachment);

            return $bytes ? hash('sha256', $bytes) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What the rest of the flow can read: `{{receipt_value}}` is the form a
     * Pixel node or an HTTP body wants, `{{receipt_amount}}` the one a message
     * does.
     *
     * @param  array<string, mixed>|null  $reading
     */
    protected function setReceiptVariables(FlowState $flowState, string $status, ?string $reason, ?array $reading = null): void
    {
        $cents = $reading['amount_cents'] ?? null;
        $stateData = $flowState->state_data ?? [];

        $stateData['receipt_status'] = $status;
        $stateData['receipt_reason'] = (string) $reason;
        $stateData['receipt_amount'] = $cents !== null ? ReceiptNodes::displayAmount($cents) : '';
        $stateData['receipt_value'] = $cents !== null ? ReceiptNodes::plainAmount($cents) : '';
        $stateData['receipt_payer'] = (string) ($reading['payer'] ?? '');
        $stateData['receipt_recipient'] = (string) ($reading['recipient'] ?? '');
        $stateData['receipt_date'] = (string) ($reading['paid_on'] ?? '');
        $stateData['receipt_id'] = (string) ($reading['transaction_id'] ?? '');

        $flowState->update(['state_data' => $stateData]);
    }

    /**
     * Report the sale to the pixels the node names, with the amount read off
     * the receipt. The event id is the receipt's, so a retried job cannot count
     * one sale twice.
     */
    protected function sendReceiptPurchaseEvent(FlowState $flowState, FlowNode $node, FlowReceipt $receipt): void
    {
        $ids = ReceiptNodes::pixelIntegrationIds($node->data ?? []);

        if ($ids === [] || $receipt->amount_cents === null) {
            return;
        }

        try {
            $conversation = $flowState->conversation;

            $integrations = Integration::forTenant((int) $receipt->tenant_id)
                ->inCategory(IntegrationCategory::Pixel)
                ->whereIn('id', $ids)
                ->where('enabled', true)
                ->get();

            $event = PixelNodes::buildEvent(
                [
                    'integration_ids' => $ids,
                    'event' => 'purchase',
                    'value' => ReceiptNodes::plainAmount((int) $receipt->amount_cents),
                    'currency' => $receipt->currency,
                ],
                fn (string $template) => $template,
                $conversation->contact,
                "receipt-{$receipt->id}",
            );

            foreach ($integrations as $integration) {
                SendPixelEvent::dispatch($integration->id, $event->toArray());
            }

            Log::info('FlowExecutor: Purchase event queued from a receipt', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
                'flow_receipt_id' => $receipt->id,
                'integrations' => $integrations->pluck('id')->all(),
            ]);
        } catch (\Throwable $th) {
            // Tracking never costs the customer their next message.
            Log::error('FlowExecutor: Error sending the purchase event for a receipt', [
                'node_id' => $node->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    protected function sendReceiptText(FlowState $flowState, string $text): void
    {
        if (trim($text) === '') {
            return;
        }

        try {
            $message = $this->sendByMessageType($flowState->conversation, ['message_type' => 'text', 'body' => $text], $flowState);

            if ($message) {
                broadcast(new MessageReceived($message));
            }
        } catch (\Throwable $th) {
            Log::error('FlowExecutor: Failed to send a receipt node message', [
                'flow_state_id' => $flowState->id,
                'error' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Stop waiting and take a branch. A rejection leaves a note saying why —
     * the customer is usually on their way to a person, and that person should
     * not have to guess.
     */
    protected function leaveReceiptNode(FlowState $flowState, FlowNode $node, string $branch, ?string $reason): void
    {
        $stateData = $flowState->state_data ?? [];
        unset($stateData[ReceiptNodes::stateKey($node->id)], $stateData[ReceiptNodes::timeoutKey($node->id)]);
        $flowState->update(['state_data' => $stateData]);

        if ($branch === ReceiptNodes::BRANCH_REJECTED) {
            SystemMessage::info(
                $flowState->conversation,
                'Payment receipt not accepted'.($reason ? " ({$reason})." : '.'),
                'flow_receipt_rejected',
                ['receipt_reason' => (string) $reason],
            );

            WhatsappAlerts::receiptRejected($flowState->conversation, $reason);
        }

        $edge = $node->outgoingEdges()->where('condition_value', $branch)->first();

        if (! $edge && $branch === ReceiptNodes::BRANCH_APPROVED) {
            $edge = $node->outgoingEdges()->whereNull('condition_value')->first();
        }

        if (! $edge) {
            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $this->followEdge($flowState, $edge, ['branch' => $branch]);
    }

    /**
     * The node, when the flow is still parked on it in a conversation the flow
     * may still act in.
     */
    protected function parkedReceiptNode(FlowState $flowState, int $nodeId): ?FlowNode
    {
        if ($flowState->status !== FlowStateStatus::Running || $flowState->current_node_id !== $nodeId) {
            return null;
        }

        $node = FlowNode::find($nodeId);
        $this->localize($flowState, $node);

        if (! $node || $node->type !== NodeType::Receipt) {
            return null;
        }

        $conversation = $flowState->conversation;

        if (! $conversation || ! in_array($conversation->status, ConversationStatus::flowEligible(), true)) {
            return null;
        }

        return $node;
    }

    /**
     * Nobody sent a file in time. Called by RunFlowReceiptTimeout; with no
     * `timeout` branch drawn the node simply goes on waiting.
     */
    public function runReceiptTimeout(int $flowStateId, int $nodeId, string $token): void
    {
        $flowState = FlowState::find($flowStateId);

        if (! $flowState || ($flowState->state_data[ReceiptNodes::timeoutKey($nodeId)] ?? null) !== $token) {
            return;
        }

        $node = $this->parkedReceiptNode($flowState, $nodeId);

        if (! $node || ! $node->outgoingEdges()->where('condition_value', ReceiptNodes::BRANCH_TIMEOUT)->exists()) {
            return;
        }

        $this->setReceiptVariables($flowState, 'timeout', null);
        $this->leaveReceiptNode($flowState, $node, ReceiptNodes::BRANCH_TIMEOUT, null);
    }

    // ────────────────────────────  Go to flow  ────────────────────────────

    /**
     * Execute a Go-to-flow node — continue in another flow, from its start.
     *
     * The conversation's one flow state is moved onto the other flow rather
     * than a second one being opened (see FlowLinkNodes for why). Variables go
     * along unless the author said otherwise; node bookkeeping never does,
     * because it is keyed by node ids of the flow being left.
     */
    protected function executeGoToFlowNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $conversation = $flowState->conversation;
        $targetId = FlowLinkNodes::targetFlowId($data);

        if ($targetId === null) {
            // Dropped on the canvas and never pointed anywhere. The node is
            // terminal either way, so the flow ends here rather than sitting
            // "running" on a step that will never do anything.
            Log::warning('FlowExecutor: Go-to-flow node has no target, ending the flow', [
                'node_id' => $node->id,
                'conversation_id' => $conversation->id,
            ]);
            $this->endFlowHere($flowState, FlowStateStatus::Completed);

            return;
        }

        $target = Flow::where('tenant_id', $conversation->connection->tenant_id)->find($targetId);
        $start = $target
            ? FlowNode::where('flow_id', $target->id)->where('type', NodeType::Start)->first()
            : null;

        if (! $target || ! $start) {
            SystemMessage::info(
                $conversation,
                'The flow tried to continue in another flow that no longer exists.',
                FlowLinkNodes::INFO_TARGET_MISSING,
            );
            $this->endFlowHere($flowState, FlowStateStatus::Failed);

            return;
        }

        $stateData = $flowState->state_data ?? [];
        $jumps = (int) ($stateData[FlowLinkNodes::JUMPS_KEY] ?? 0) + 1;

        if ($jumps > FlowLinkNodes::MAX_CONSECUTIVE_JUMPS) {
            SystemMessage::info(
                $conversation,
                'The flow stopped: it kept moving between flows without the customer writing, which looks like a loop.',
                FlowLinkNodes::INFO_LOOP,
                ['count' => FlowLinkNodes::MAX_CONSECUTIVE_JUMPS],
            );
            $this->endFlowHere($flowState, FlowStateStatus::Failed);

            Log::warning('FlowExecutor: Go-to-flow loop stopped', [
                'conversation_id' => $conversation->id,
                'trail' => $stateData[FlowLinkNodes::TRAIL_KEY] ?? [],
            ]);

            return;
        }

        $carried = FlowLinkNodes::carriedState($stateData, FlowLinkNodes::carriesVariables($data));
        $carried[FlowLinkNodes::JUMPS_KEY] = $jumps;
        $carried[FlowLinkNodes::TRAIL_KEY] = array_slice(
            array_merge((array) ($stateData[FlowLinkNodes::TRAIL_KEY] ?? []), [(int) $flowState->flow_id]),
            -20,
        );

        $fromFlowId = (int) $flowState->flow_id;

        $flowState->update([
            'flow_id' => $target->id,
            'current_node_id' => $start->id,
            'state_data' => $carried,
            'status' => FlowStateStatus::Running,
            'completed_at' => null,
        ]);
        $flowState->unsetRelation('currentNode');
        $flowState->unsetRelation('flow');

        // Written into the thread because nothing else says it: an agent
        // reading a conversation that switched from "Vendas" to "Suporte" would
        // otherwise see the bot change subject for no reason.
        SystemMessage::info(
            $conversation,
            "The flow continued in \"{$target->name}\".",
            FlowLinkNodes::INFO_JUMPED,
            ['flow' => $target->name],
        );

        Log::info('FlowExecutor: Continuing in another flow', [
            'conversation_id' => $conversation->id,
            'from_flow_id' => $fromFlowId,
            'to_flow_id' => $target->id,
            'jumps' => $jumps,
        ]);

        $this->executeFromNode($flowState, $start);
    }

    // ────────────────────────────  Split test  ────────────────────────────

    /**
     * Execute a Split test node — send the conversation down one variant.
     *
     * Only variants with an edge compete: a conversation dealt to an output
     * nobody wired would be counted for a funnel it never saw, and the test
     * would compare a real funnel against silence. With none wired the path
     * ends here, like any unwired branch.
     *
     * The variant's label is kept in {{split_variant}}, so a later node can
     * say which funnel the customer came through — to a pixel, to an API, in
     * a note.
     */
    protected function executeSplitTestNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $wired = $node->outgoingEdges()
            ->whereNotNull('condition_value')
            ->pluck('condition_value')
            ->all();

        $candidates = array_values(array_filter(
            SplitTestNodes::variants($data),
            fn (array $variant) => in_array($variant['id'], $wired, true),
        ));

        $variantId = SplitTests::assign($flowState, $node, $candidates);

        if ($variantId === null) {
            Log::info('FlowExecutor: Split test has no wired variant, flow path ends (flow state preserved)', [
                'node_id' => $node->id,
                'flow_state_id' => $flowState->id,
            ]);

            return;
        }

        $label = collect($candidates)->firstWhere('id', $variantId)['label'] ?? $variantId;

        $stateData = $flowState->state_data ?? [];
        $stateData[SplitTestNodes::VARIABLE] = $label;
        $flowState->update(['state_data' => $stateData]);

        $this->moveToNextNodeByBranch($flowState, $node, $variantId);
    }

    /**
     * Execute a phone router node — pick the path by the lead's number.
     *
     * The number comes from ContactIdentity, the same reading {{contact.phone}}
     * uses: only channels addressed by phone have one, so an Instagram or
     * Telegram conversation takes the `unknown` output. Nothing is sent and
     * nothing waits; the flow moves on at once.
     */
    protected function executePhoneRouterNode(FlowState $flowState, FlowNode $node): void
    {
        $data = $node->data ?? [];
        $wired = $node->outgoingEdges()
            ->whereNotNull('condition_value')
            ->pluck('condition_value')
            ->all();

        $phone = ContactIdentity::for($flowState->conversation?->contact)['phone'] ?? null;
        $result = PhoneRouterNodes::resolve(PhoneRouterNodes::routes($data), $phone, $wired);

        $stateData = $flowState->state_data ?? [];
        $stateData[PhoneRouterNodes::VARIABLE_DDI] = $result['ddi'];
        $stateData[PhoneRouterNodes::VARIABLE_DDD] = $result['ddd'];
        $stateData[PhoneRouterNodes::VARIABLE_ROUTE] = $result['route'];
        $flowState->update(['state_data' => $stateData]);

        if ($result['branch'] === null) {
            Log::info('FlowExecutor: Phone router has no wired output for this number, flow path ends (flow state preserved)', [
                'node_id' => $node->id,
                'flow_state_id' => $flowState->id,
                'route' => $result['route'],
                'ddi' => $result['ddi'],
            ]);

            return;
        }

        $this->moveToNextNodeByBranch($flowState, $node, $result['branch']);
    }

    /** End the flow on a node that has nowhere to go, and clear its live line. */
    protected function endFlowHere(FlowState $flowState, FlowStateStatus $status): void
    {
        $flowState->update([
            'status' => $status,
            'completed_at' => now(),
        ]);

        LiveActivity::idle($flowState->conversation);

        // Nothing will answer this conversation any more; if it was still in
        // the AI tab, the queue is where somebody will see it.
        $this->releaseAiHandling($flowState->conversation);
    }

    /**
     * Send a message dispatched by `message_type`.
     * Passes `attachment_url` straight through to the channel handlers as a
     * `media_url`, so media is sent by URL (fast-path) without a
     * download/re-upload round trip. Handlers fall back to downloading the URL
     * only when the channel rejects it or needs transcoding.
     */
    protected function sendByMessageType(Conversation $conversation, array $nodeData, ?FlowState $flowState = null): ?Message
    {
        $messageType = $nodeData['message_type'] ?? 'text';
        $body = $nodeData['body'] ?? '';
        $attachmentUrl = $nodeData['attachment_url'] ?? null;

        // Substitute {{variable}} placeholders with values stored in the flow
        // (Response inputs, HTTP response mappings, contact/conversation fields)
        // before the text/media is sent to the conversation.
        if ($flowState) {
            $body = $this->interpolateVariables((string) $body, $flowState);
            if ($attachmentUrl) {
                $attachmentUrl = $this->interpolateVariables((string) $attachmentUrl, $flowState);
            }
        }

        $send = function (?Message $message) use ($flowState): ?Message {
            if ($message && $flowState) {
                $message->update(['sent_by_flow_id' => $flowState->flow_id]);
            }

            return $message;
        };

        if ($messageType === 'text' || ! $attachmentUrl) {
            return $send($this->messageService->sendMessage($conversation, [
                'message' => $body,
            ]));
        }

        $viewOnce = (bool) ($nodeData['view_once'] ?? false);

        return $send(match ($messageType) {
            'image' => $this->messageService->sendImage($conversation, [
                'media_url' => $attachmentUrl,
                'message' => $body,
                'view_once' => $viewOnce,
            ]),
            'audio' => $this->messageService->sendAudio($conversation, [
                'media_url' => $attachmentUrl,
            ]),
            'video' => $this->messageService->sendVideo($conversation, [
                'media_url' => $attachmentUrl,
                'message' => $body,
                'view_once' => $viewOnce,
            ]),
            'document' => $this->messageService->sendDocument($conversation, [
                'media_url' => $attachmentUrl,
                'message' => $body,
            ]),
            'sticker' => $this->messageService->sendSticker($conversation, [
                'media_url' => $attachmentUrl,
            ]),
            default => $this->messageService->sendMessage($conversation, [
                'message' => $body,
            ]),
        });
    }
}
