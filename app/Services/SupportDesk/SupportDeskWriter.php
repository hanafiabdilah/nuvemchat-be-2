<?php

namespace App\Services\SupportDesk;

use App\Enums\Conversation\Status;
use App\Enums\Conversation\Type;
use App\Events\ConversationUpdated;
use App\Events\MessageReceived;
use App\Exceptions\PublicApiException;
use App\Models\AiProactiveMessage;
use App\Models\ApiKey;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Flow\FlowExecutor;
use App\Services\Message\MessageService;
use App\Services\Messaging\MessagingWindow;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * A member of the team answering a customer from the workspace's own back
 * office instead of the inbox.
 *
 * The message goes out as that person (`sent_by_user_id`), exactly like one
 * typed in the panel. The thread keeps its place: a waiting conversation stays
 * in the queue for whoever comes on shift, because the person answering from
 * outside is not going to sit in it. Only a thread the AI is serving moves —
 * to the queue, flow stopped — or the AI would keep talking over the answer.
 *
 * Same idempotency record as AiProactiveMessageService and for the same
 * reason: the caller retries on a timeout, and a timeout says nothing about
 * whether WhatsApp took the text.
 */
class SupportDeskWriter
{
    /** An unresolved send holds its retries this long before it counts as dead. */
    public const STALE_MINUTES = 10;

    public function __construct(
        private MessageService $messages,
        private FlowExecutor $flows,
    ) {}

    /** @return array{status: int, body: array<string, mixed>} */
    public function reply(int $tenantId, ApiKey $key, string $idempotencyKey, int $conversationId, int $userId, string $text): array
    {
        if ($replay = $this->replay($tenantId, $idempotencyKey)) {
            return $replay;
        }

        $conversation = Conversation::with(['connection', 'contact'])
            ->whereHas('connection', fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('type', Type::Private)
            ->whereNull('exclusive_at')
            ->find($conversationId);

        if (! $conversation) {
            throw new PublicApiException('Conversa não encontrada.', 'conversation_not_found', 404);
        }

        $user = User::where('tenant_id', $tenantId)->whereNull('deactivated_at')->find($userId);

        if (! $user) {
            throw new PublicApiException('Atendente não encontrado nesta conta.', 'user_not_found', 422);
        }

        if ($conversation->status === Status::Resolved) {
            throw new PublicApiException('Esta conversa foi encerrada.', 'conversation_closed', 409);
        }

        if (! MessagingWindow::isOpen($conversation)) {
            throw new PublicApiException(
                'A janela de mensagens deste canal está fechada; só é possível escrever depois que o cliente enviar uma nova mensagem.',
                'messaging_window_closed',
            );
        }

        try {
            $record = AiProactiveMessage::create([
                'tenant_id' => $tenantId,
                'api_key_id' => $key->id,
                'idempotency_key' => $idempotencyKey,
                'conversation_id' => $conversation->id,
                'payload' => ['source' => 'support_desk', 'user_id' => $user->id, 'text' => $text],
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->replay($tenantId, $idempotencyKey) ?? throw $this->inProgress();
        }

        $this->releaseFromAi($conversation);

        try {
            $message = $this->messages->sendMessage($conversation, ['message' => $text]);
        } catch (\Throwable $th) {
            // The row stays: the text may have reached the channel anyway.
            $this->markFailed($record, $th->getMessage());

            throw $th;
        }

        if (! $message) {
            $this->markFailed($record, 'the channel handler returned nothing');

            throw new PublicApiException('O canal não aceitou a mensagem. Tente novamente em instantes.', 'message_not_sent', 502);
        }

        $message->update(['sent_by_user_id' => $user->id]);

        $body = ['message_id' => $message->id, 'conversation_id' => $conversation->id, 'duplicate' => false];
        $record->update(['message_id' => $message->id, 'status' => AiProactiveMessage::STATUS_SENT, 'result' => $body]);

        broadcast(new MessageReceived($message));
        broadcast(new ConversationUpdated($conversation->fresh()->load('contact')));

        Log::info('SupportDesk: a member of the team answered from the back office', [
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'user_id' => $user->id,
            'api_key_id' => $key->id,
        ]);

        return ['status' => 201, 'body' => $body];
    }

    /**
     * Compare-and-set, like FlowExecutor's own handoff: an agent may be taking
     * the thread over at this very moment, and theirs wins.
     */
    private function releaseFromAi(Conversation $conversation): void
    {
        if ($conversation->status !== Status::AiHandling) {
            return;
        }

        $moved = Conversation::whereKey($conversation->getKey())
            ->where('status', Status::AiHandling->value)
            ->update([
                'status' => Status::Pending->value,
                'needs_human' => true,
                'handoff_reason' => 'flow_requested',
                'handoff_at' => now(),
                'user_id' => null,
            ]);

        $conversation->refresh();

        if ($moved > 0) {
            $this->flows->stopFlow($conversation);
        }
    }

    private function markFailed(AiProactiveMessage $record, string $reason): void
    {
        $record->update([
            'status' => AiProactiveMessage::STATUS_FAILED,
            'payload' => array_merge((array) $record->payload, ['error' => $reason]),
        ]);

        Log::warning('SupportDesk: the channel did not take the message', [
            'conversation_id' => $record->conversation_id,
            'idempotency_key' => $record->idempotency_key,
            'error' => $reason,
        ]);
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function replay(int $tenantId, string $idempotencyKey): ?array
    {
        $record = AiProactiveMessage::where('tenant_id', $tenantId)->where('idempotency_key', $idempotencyKey)->first();

        if (! $record) {
            return null;
        }

        if ($record->result !== null) {
            return ['status' => 200, 'body' => array_merge($record->result, ['duplicate' => true])];
        }

        if ($record->created_at?->lt(now()->subMinutes(self::STALE_MINUTES))) {
            $record->delete();

            return null;
        }

        throw $this->inProgress();
    }

    private function inProgress(): PublicApiException
    {
        return new PublicApiException(
            'Esta mensagem ainda está sendo enviada, ou o envio não foi confirmado. Tente de novo em alguns minutos.',
            'message_in_progress',
            409,
        );
    }
}
