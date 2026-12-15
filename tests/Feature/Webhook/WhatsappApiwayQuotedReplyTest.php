<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Message\SenderType;
use App\Models\Connection;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Webhook\Handlers\Chat\WhatsappApiwayHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * A reply made on a phone (the customer's, or the business's own) carries the
 * quoted id in contextInfo.stanzaID; the panel used to drop it, so the thread
 * showed the words without the message they answered.
 */
function quotedReplyConnection(): Connection
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);

    return Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => Channel::WhatsappApiway,
        'name' => 'WhatsApp',
        'status' => ConnectionStatus::Active,
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);
}

function quotedReplyEvent(string $id, array $message, bool $fromMe = false): array
{
    return [
        'type' => 'Message',
        'event' => [
            'Info' => [
                'ID' => $id,
                'Chat' => '204457707106524@lid',
                'Sender' => $fromMe ? '110467263533107@lid' : '204457707106524:97@lid',
                'SenderAlt' => $fromMe ? null : '6282122787699:97@s.whatsapp.net',
                'RecipientAlt' => $fromMe ? '6282122787699@s.whatsapp.net' : null,
                'PushName' => 'h',
                'IsFromMe' => $fromMe,
                'IsGroup' => false,
                'Timestamp' => '2026-12-15T00:24:52-03:00',
            ],
            'Message' => $message,
        ],
    ];
}

test('a customer reply from the phone is linked to the message it quotes', function () {
    Event::fake();
    $connection = quotedReplyConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, quotedReplyEvent('3BAFC5A1A50EA33D10BF', ['conversation' => 'Test']));

    // The shape production delivered for conversation 54101.
    $handler->handle($connection, quotedReplyEvent('3BB1CC0D723D4909D07A', [
        'extendedTextMessage' => [
            'contextInfo' => [
                'participant' => '204457707106524@lid',
                'quotedMessage' => ['conversation' => 'Test'],
                'quotedType' => 0,
                'stanzaID' => '3BAFC5A1A50EA33D10BF',
            ],
            'text' => 'kkk',
        ],
        'messageContextInfo' => ['deviceListMetadataVersion' => 2],
    ]));

    $quoted = Message::where('external_id', '3BAFC5A1A50EA33D10BF')->sole();
    $reply = Message::where('external_id', '3BB1CC0D723D4909D07A')->sole();

    expect($reply->body)->toBe('kkk')
        ->and($reply->replied_message_id)->toBe($quoted->id);
});

test('a captioned media reply is linked too', function () {
    Event::fake();
    Queue::fake(); // the photo's download is not what this is about
    $connection = quotedReplyConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, quotedReplyEvent('ORIGINAL-1', ['conversation' => 'manda a foto']));
    $handler->handle($connection, quotedReplyEvent('PHOTO-1', [
        'imageMessage' => [
            'caption' => 'aqui',
            'contextInfo' => ['stanzaID' => 'ORIGINAL-1', 'quotedMessage' => ['conversation' => 'manda a foto']],
        ],
    ]));

    expect(Message::where('external_id', 'PHOTO-1')->sole()->replied_message_id)
        ->toBe(Message::where('external_id', 'ORIGINAL-1')->value('id'));
});

test('a reply the business typed on its own phone is linked', function () {
    Event::fake();
    $connection = quotedReplyConnection();
    $handler = new WhatsappApiwayHandler;

    $handler->handle($connection, quotedReplyEvent('CUSTOMER-1', ['conversation' => 'tem desconto?']));
    $handler->handle($connection, quotedReplyEvent('ECHO-1', [
        'extendedTextMessage' => [
            'text' => 'tem sim',
            'contextInfo' => ['stanzaID' => 'CUSTOMER-1', 'quotedMessage' => ['conversation' => 'tem desconto?']],
        ],
    ], fromMe: true));

    $echo = Message::where('external_id', 'ECHO-1')->sole();

    expect($echo->sender_type)->toBe(SenderType::Outgoing)
        ->and($echo->replied_message_id)->toBe(Message::where('external_id', 'CUSTOMER-1')->value('id'));
});

test('a quote of a message we never stored stays unlinked', function () {
    Event::fake();
    $connection = quotedReplyConnection();

    (new WhatsappApiwayHandler)->handle($connection, quotedReplyEvent('REPLY-1', [
        'extendedTextMessage' => [
            'text' => 'e isso?',
            'contextInfo' => ['stanzaID' => 'NEVER-SEEN', 'quotedMessage' => ['conversation' => 'velho']],
        ],
    ]));

    expect(Message::where('external_id', 'REPLY-1')->sole()->replied_message_id)->toBeNull();
});
