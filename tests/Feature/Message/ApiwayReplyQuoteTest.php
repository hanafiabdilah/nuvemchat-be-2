<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Message\Handlers\WhatsappApiwayHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * On the core's send-* routes `messageId` is the id the NEW message gets; the
 * quote goes in `replyTo`. Sending the quoted id as `messageId` delivered every
 * panel reply unquoted.
 */
function apiwayReplyFixture(): array
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);

    $connection = Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => Channel::WhatsappApiway,
        'name' => 'WhatsApp',
        'status' => ConnectionStatus::Active,
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);

    $conversation = Conversation::create([
        'tenant_id' => $tenant->id,
        'contact_id' => Contact::create([
            'tenant_id' => $tenant->id,
            'external_id' => '5511999990000',
            'name' => 'Cliente',
        ])->id,
        'connection_id' => $connection->id,
        'external_id' => '5511999990000',
        'status' => ConversationStatus::Active,
    ]);

    $quoted = $conversation->messages()->create([
        'external_id' => 'QUOTED-3EB0',
        'sender_type' => SenderType::Incoming,
        'message_type' => MessageType::Text,
        'body' => 'qual o preço?',
        'sent_at' => now(),
    ]);

    return [$conversation, $quoted];
}

function apiwayReplyResponse(string $id): array
{
    return ['success' => true, 'data' => ['code' => 200, 'data' => ['Id' => $id], 'success' => true]];
}

test('a text reply quotes the message through replyTo', function () {
    Event::fake();
    Http::fake(['*/v1/message/send-text*' => Http::response(apiwayReplyResponse('NEW-TEXT'))]);
    [$conversation, $quoted] = apiwayReplyFixture();

    $message = (new WhatsappApiwayHandler)->handleSendMessage($conversation, [
        'message' => 'R$ 10',
        'replied_message_id' => $quoted->id,
    ]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'send-text')
        && $request['replyTo'] === 'QUOTED-3EB0'
        && ! isset($request['messageId']));

    expect($message->external_id)->toBe('NEW-TEXT')
        ->and($message->replied_message_id)->toBe($quoted->id);
});

test('a media reply sent by URL quotes the message through replyTo', function () {
    Event::fake();
    Http::fake(['*/v1/message/send-image*' => Http::response(apiwayReplyResponse('NEW-IMG'))]);
    [$conversation, $quoted] = apiwayReplyFixture();

    (new WhatsappApiwayHandler)->handleSendImage($conversation, [
        'media_url' => 'https://cdn.example.com/foto.jpg',
        'replied_message_id' => $quoted->id,
    ]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'send-image')
        && $request['replyTo'] === 'QUOTED-3EB0'
        && ! isset($request['messageId']));
});

test('a media reply sent as a file quotes the message through replyTo', function () {
    Event::fake();
    Http::fake(['*/v1/message/send-document*' => Http::response(apiwayReplyResponse('NEW-DOC'))]);
    [$conversation, $quoted] = apiwayReplyFixture();

    (new WhatsappApiwayHandler)->handleSendDocument($conversation, [
        'document' => UploadedFile::fake()->createWithContent('Contrato.pdf', '%PDF-1.4 contrato'),
        'replied_message_id' => $quoted->id,
    ]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'send-document')
        && $request['replyTo'] === 'QUOTED-3EB0'
        && ! isset($request['messageId']));
});

test('a message that is not a reply sends neither field', function () {
    Event::fake();
    Http::fake(['*/v1/message/send-text*' => Http::response(apiwayReplyResponse('NEW-PLAIN'))]);
    [$conversation] = apiwayReplyFixture();

    (new WhatsappApiwayHandler)->handleSendMessage($conversation, ['message' => 'oi']);

    Http::assertSent(fn (Request $request) => ! isset($request['replyTo']) && ! isset($request['messageId']));
});
