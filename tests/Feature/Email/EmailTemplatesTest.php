<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Http\Resources\MessageResource;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\EmailTemplate;
use App\Models\GalleryAsset;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Broadcast\BroadcastSender;
use App\Services\Email\EmailSmtpTransportFactory;
use App\Services\Message\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\BroadcastFixtures;
use Tests\Support\SesFixtures;

/*
 * Signatures, e-mail templates (tokens + Gallery attachments by reference)
 * and the same attachments in campaigns and forwards.
 */

uses(RefreshDatabase::class);

class TemplateMailTransport implements TransportInterface
{
    /** @var array<int, RawMessage> */
    public array $messages = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?\Symfony\Component\Mailer\SentMessage
    {
        $this->messages[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return 'template-mail://smtp';
    }
}

class TemplateMailTransportFactory extends EmailSmtpTransportFactory
{
    public function __construct(public readonly TemplateMailTransport $transport) {}

    public function make(array $credentials, string $password): TransportInterface
    {
        return $this->transport;
    }
}

function templateMailTransport(): TemplateMailTransport
{
    $transport = new TemplateMailTransport;
    app()->instance(EmailSmtpTransportFactory::class, new TemplateMailTransportFactory($transport));

    return $transport;
}

function templateMailbox(User $user): Connection
{
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id,
        'channel' => Channel::Email,
        'name' => 'Comercial',
        'status' => ConnectionStatus::Active,
        'credentials' => [
            'email' => 'vendas@example.com',
            'password' => Crypt::encryptString('secret'),
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
        ],
    ]);
    $user->connections()->syncWithoutDetaching([$connection->id]);

    return $connection;
}

function templateGalleryFile(int $tenantId, string $name = 'Apresentação.pdf', int $size = 2048, array $overrides = []): GalleryAsset
{
    $path = 'gallery/'.$tenantId.'/'.Str::random(10).'.pdf';
    Storage::disk((string) config('gallery.disk', 'local'))->put($path, '%PDF-1.4 apresentacao');

    return GalleryAsset::create([
        'tenant_id' => $tenantId,
        'uuid' => (string) Str::uuid(),
        'public_filename' => 'apresentacao.pdf',
        'name' => $name,
        'path' => $path,
        'mime_type' => 'application/pdf',
        'type' => 'document',
        'size_bytes' => $size,
        'checksum' => hash('sha256', Str::random(20)),
        ...$overrides,
    ]);
}

beforeEach(function () {
    Storage::fake('local');
});

test('a signature is the person\'s own, cleaned, and can stay out of replies', function () {
    $user = BroadcastFixtures::user([]);

    $this->actingAs($user)->putJson('/api/email/signature', [
        'html' => '<p><strong>Ana</strong> · Loja</p><script>x()</script>',
        'in_replies' => false,
    ])->assertOk()
        ->assertJsonPath('data.in_replies', false);

    $html = $this->actingAs($user)->getJson('/api/email/signature')->json('data.html');
    expect($html)->toContain('<strong>Ana</strong>')->not->toContain('script');

    // Emptied: no signature at all, not an empty paragraph.
    $this->actingAs($user)->putJson('/api/email/signature', ['html' => '<p></p>', 'in_replies' => true])
        ->assertJsonPath('data.html', null);
});

test('anyone keeps personal templates; workspace ones need the permission', function () {
    $owner = BroadcastFixtures::user(['email-templates.manage']);
    $agent = BroadcastFixtures::coworker($owner, []);

    $this->actingAs($agent)->postJson('/api/email/templates', [
        'name' => 'Para todos', 'html' => '<p>Oi</p>', 'scope' => 'workspace',
    ])->assertStatus(422)->assertJsonValidationErrors('scope');

    $mine = $this->actingAs($agent)->postJson('/api/email/templates', [
        'name' => 'Meu', 'subject' => 'Olá', 'html' => '<p>Oi {{contact.first_name}}</p>', 'scope' => 'personal',
    ])->assertCreated()->json('data');
    expect($mine['scope'])->toBe('personal')->and($mine['can_edit'])->toBeTrue();

    $shared = $this->actingAs($owner)->postJson('/api/email/templates', [
        'name' => 'Apresentação', 'html' => '<p>Oi</p>', 'scope' => 'workspace',
    ])->assertCreated()->json('data');

    // The agent sees the shared one (read-only) and their own; the owner never sees the agent's.
    $agentList = collect($this->actingAs($agent)->getJson('/api/email/templates')->json('data'));
    expect($agentList->pluck('name')->sort()->values()->all())->toBe(['Apresentação', 'Meu'])
        ->and($agentList->firstWhere('id', $shared['id'])['can_edit'])->toBeFalse();
    expect(collect($this->actingAs($owner)->getJson('/api/email/templates')->json('data'))->pluck('name')->all())->toBe(['Apresentação']);

    $this->actingAs($agent)->putJson("/api/email/templates/{$shared['id']}", [
        'name' => 'X', 'html' => '<p>X</p>', 'scope' => 'workspace',
    ])->assertForbidden();
    $this->actingAs($owner)->deleteJson("/api/email/templates/{$mine['id']}")->assertNotFound();
});

test('a template only attaches this workspace\'s permanent gallery files', function () {
    $user = BroadcastFixtures::user([]);
    $other = BroadcastFixtures::user([]);
    $foreign = templateGalleryFile($other->tenant_id);
    $chatFile = templateGalleryFile($user->tenant_id, overrides: ['origin' => 'message']);
    $deck = templateGalleryFile($user->tenant_id);

    foreach ([$foreign, $chatFile] as $asset) {
        $this->actingAs($user)->postJson('/api/email/templates', [
            'name' => 'T', 'html' => '<p>Oi</p>', 'scope' => 'personal', 'attachments' => [$asset->id],
        ])->assertStatus(422)->assertJsonValidationErrors('attachments');
    }

    $template = $this->actingAs($user)->postJson('/api/email/templates', [
        'name' => 'T', 'html' => '<p>Oi</p>', 'scope' => 'personal', 'attachments' => [$deck->id],
    ])->assertCreated()->json('data');

    expect($template['attachments'][0]['name'])->toBe('Apresentação.pdf')
        ->and($template['attachments'][0]['missing'])->toBeFalse();

    // Deleted from the gallery later: listed as missing, not silently dropped.
    $deck->delete();
    $listed = $this->actingAs($user)->getJson('/api/email/templates')->json('data.0.attachments.0');
    expect($listed['missing'])->toBeTrue();
});

test('composing from a template fills the tokens and attaches the gallery file by reference', function () {
    $transport = templateMailTransport();
    $user = BroadcastFixtures::user([]);
    $connection = templateMailbox($user);
    $deck = templateGalleryFile($user->tenant_id);

    $response = $this->actingAs($user)->postJson('/api/conversations/compose-email', [
        'connection_id' => $connection->id,
        'to' => 'maya@example.com',
        'name' => 'Maya & <Lestari>',
        'subject' => 'Proposta para {{contact.first_name}}',
        'html' => '<p>Olá {{contact.name}}</p>',
        'gallery_attachments' => [$deck->id],
    ])->assertCreated();

    /** @var Email $sent */
    $sent = $transport->messages[0];
    expect($sent->getSubject())->toBe('Proposta para Maya')
        ->and($sent->getHtmlBody())->toContain('Olá Maya &amp; &lt;Lestari&gt;')
        ->and($sent->getAttachments())->toHaveCount(1)
        ->and($sent->getAttachments()[0]->getFilename())->toBe('Apresentação.pdf')
        ->and($sent->getAttachments()[0]->getBody())->toBe('%PDF-1.4 apresentacao');

    $message = Message::findOrFail($response->json('sent_message.id'));
    $entry = $message->meta['email']['attachments'][0];
    expect($entry)->not->toHaveKey('path')
        ->and($entry['gallery_asset_id'])->toBe($deck->id);

    // Linked to the asset, no copy stored.
    $resource = (new MessageResource($message))->toArray(request());
    expect($resource['meta']['email']['attachments'][0]['url'])->toBe($deck->publicUrl());
    expect(collect(Storage::disk('local')->allFiles('media'))->filter(fn ($f) => str_ends_with($f, '.pdf')))->toBeEmpty();
});

test('a reply from a template fills the tokens for the thread\'s contact', function () {
    $transport = templateMailTransport();
    $user = BroadcastFixtures::user([]);
    $connection = templateMailbox($user);
    $contact = BroadcastFixtures::contact($user, 'rudi@example.com', 'Rudi Hartono', Channel::Email);
    $conversation = Conversation::create([
        'contact_id' => $contact->id, 'connection_id' => $connection->id, 'user_id' => $user->id,
        'external_id' => 'email:t', 'status' => ConversationStatus::Active,
    ]);
    $deck = templateGalleryFile($user->tenant_id);

    (new MessageService)->sendMessage($conversation, [
        'html' => '<p>Oi {{contact.first_name}}</p>',
        'gallery_attachments' => [$deck->id],
    ]);

    expect($transport->messages[0]->getHtmlBody())->toContain('Oi Rudi')
        ->and($transport->messages[0]->getAttachments())->toHaveCount(1);
});

test('gallery attachments past 25 MB are refused before anything is sent', function () {
    $transport = templateMailTransport();
    $user = BroadcastFixtures::user([]);
    $connection = templateMailbox($user);
    $big = templateGalleryFile($user->tenant_id, size: 26 * 1024 * 1024);

    $this->actingAs($user)->postJson('/api/conversations/compose-email', [
        'connection_id' => $connection->id, 'to' => 'a@example.com', 'subject' => 'x',
        'html' => '<p>x</p>', 'gallery_attachments' => [$big->id],
    ])->assertStatus(422)->assertJsonValidationErrors('gallery_attachments');

    expect($transport->messages)->toBeEmpty();
});

test('a customer campaign carries the gallery file to each person without copying it', function () {
    Queue::fake();
    $user = BroadcastFixtures::user(['broadcasts.view', 'broadcasts.create', 'broadcasts.send', 'customers.view']);
    $connection = templateMailbox($user);
    // Campaigns only leave through SES, from a verified domain.
    SesFixtures::ready($user->tenant_id);
    $deck = templateGalleryFile($user->tenant_id);
    $maya = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Maya', 'email' => 'maya@example.com']);

    $id = $this->actingAs($user)->postJson('/api/broadcasts/customers', [
        'connection_id' => $connection->id,
        'subject' => 'Apresentação',
        'html' => '<p>Oi {{contact.first_name}}</p>',
        'gallery_attachments' => [$deck->id],
        'ids' => [$maya->id],
    ])->assertCreated()->json('data.id');

    $broadcast = Broadcast::findOrFail($id);
    expect($broadcast->payload['gallery_attachments'])->toBe([$deck->id]);

    $transport = SesFixtures::mailer();
    app(BroadcastSender::class)->send($broadcast, BroadcastRecipient::where('broadcast_id', $id)->firstOrFail());

    expect($transport->messages[0]->getAttachments())->toHaveCount(1)
        ->and($transport->messages[0]->getHtmlBody())->toContain('Oi Maya');
});

test('forwarding a mail that carried a gallery file sends the file again', function () {
    $transport = templateMailTransport();
    $user = BroadcastFixtures::user([]);
    $connection = templateMailbox($user);
    $deck = templateGalleryFile($user->tenant_id);

    $sentId = $this->actingAs($user)->postJson('/api/conversations/compose-email', [
        'connection_id' => $connection->id, 'to' => 'maya@example.com', 'subject' => 'Deck',
        'html' => '<p>Segue</p>', 'gallery_attachments' => [$deck->id],
    ])->json('sent_message.id');
    $sent = Message::findOrFail($sentId);

    $this->actingAs($user)->postJson("/api/conversations/{$sent->conversation_id}/messages/{$sent->id}/forward", [
        'to' => 'rudi@example.com',
    ])->assertCreated();

    expect($transport->messages)->toHaveCount(2)
        ->and($transport->messages[1]->getAttachments())->toHaveCount(1);
});
