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
use App\Services\Email\EmailSmtpTransportFactory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

uses(RefreshDatabase::class);

class ForwardCapturingTransport implements TransportInterface
{
    /** @var array<int, Email> */
    public array $messages = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?\Symfony\Component\Mailer\SentMessage
    {
        $this->messages[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return 'capturing://forward';
    }
}

class ForwardTransportFactory extends EmailSmtpTransportFactory
{
    public function __construct(public readonly ForwardCapturingTransport $transport) {}

    public function make(array $credentials, string $password): TransportInterface
    {
        return $this->transport;
    }
}

/**
 * An e-mail thread with one received message that carries a PDF, an inline
 * image the HTML refers to, and an attachment already purged by retention.
 *
 * @return array{0: User, 1: Conversation, 2: Message, 3: ForwardCapturingTransport}
 */
function forwardFixture(): array
{
    Storage::fake('local');
    $transport = new ForwardCapturingTransport;
    app()->instance(EmailSmtpTransportFactory::class, new ForwardTransportFactory($transport));

    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();

    $connection = Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => Channel::Email,
        'name' => 'Suporte',
        'status' => ConnectionStatus::Active,
        'credentials' => [
            'email' => 'inbox@example.com',
            'password' => Crypt::encryptString('secret-password'),
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
        ],
    ]);
    $user->connections()->syncWithoutDetaching([$connection->id]);

    $contact = Contact::create([
        'tenant_id' => $tenant->id,
        'external_id' => 'cliente@example.com',
        'channel' => Channel::Email,
        'name' => 'Taisa Souza',
    ]);

    $conversation = Conversation::create([
        'contact_id' => $contact->id,
        'connection_id' => $connection->id,
        'user_id' => $user->id,
        'external_id' => 'email:thread-docs',
        'status' => ConversationStatus::Active,
    ]);

    Storage::disk('local')->put('media/1/0/CTPS.pdf', '%PDF-1.5 ctps');
    Storage::disk('local')->put('media/1/1/logo.png', 'png-bytes');
    Storage::disk('local')->put('media/1/body.html', '<html><head><style>p{color:red}</style></head><body><p>Seguem os documentos</p><img src="cid:logo123"></body></html>');

    $original = $conversation->messages()->create([
        'external_id' => 'docs@example.com',
        'sender_type' => SenderType::Incoming,
        'message_type' => MessageType::Text,
        'body' => 'Seguem os documentos',
        'sent_at' => Carbon::parse('2026-11-10 00:53:25'),
        'meta' => ['email' => [
            'subject' => 'Documentos admissão',
            'from' => 'cliente@example.com',
            'to' => ['inbox@example.com'],
            'message_id' => 'docs@example.com',
            'html_path' => 'media/1/body.html',
            'attachments' => [
                ['name' => 'CTPS.pdf', 'content_type' => 'application/pdf', 'content_id' => 'f_1', 'path' => 'media/1/0/CTPS.pdf'],
                ['name' => 'logo.png', 'content_type' => 'image/png', 'content_id' => 'logo123', 'path' => 'media/1/1/logo.png'],
                ['name' => 'old.pdf', 'content_type' => 'application/pdf', 'expired' => true],
            ],
        ]],
    ]);

    Sanctum::actingAs($user);

    return [$user, $conversation, $original, $transport];
}

test('an e-mail is forwarded with its attachments, its HTML and the agent note', function () {
    $this->withoutMiddleware();
    [$user, $conversation, $original, $transport] = forwardFixture();

    $response = $this->postJson("/api/conversations/{$conversation->id}/messages/{$original->id}/forward", [
        'to' => 'RH@empresa.com',
        'message' => 'Segue a documentação da Taisa.',
        'skip_attachments' => [2],
    ]);

    $response->assertCreated();

    /** @var Email $sent */
    $sent = $transport->messages[0];
    expect($sent->getSubject())->toBe('Fwd: Documentos admissão')
        ->and($sent->getTo()[0]->getAddress())->toBe('rh@empresa.com')
        // A new mail, not a reply in someone else's thread.
        ->and($sent->getHeaders()->has('In-Reply-To'))->toBeFalse()
        ->and($sent->getTextBody())->toContain("Segue a documentação da Taisa.\n\n---------- Mensagem encaminhada ----------")
        ->and($sent->getTextBody())->toContain('De: Taisa Souza <cliente@example.com>')
        ->and($sent->getTextBody())->toContain('Seguem os documentos')
        // Note and header go inside <body>, so the original's styles still apply.
        ->and($sent->getHtmlBody())->toContain('<head><style>p{color:red}</style></head><body><div>Segue a documenta')
        ->and($sent->getHtmlBody())->toContain('<img src="cid:');

    $parts = collect($sent->getAttachments());
    expect($parts->map->getFilename()->all())->toBe(['CTPS.pdf', 'logo.png']);

    // Referenced by the HTML: travels inline, and the cid: in the HTML that
    // leaves points at it (the id written by Gmail has no "@", so Symfony
    // issues a valid one and rewrites the reference).
    $sent->toString();
    $logo = $parts->first(fn ($p) => $p->getFilename() === 'logo.png');
    expect($logo->getDisposition())->toBe('inline')
        ->and($sent->toString())->toContain('cid:'.$logo->getContentId())
        ->and($parts->first(fn ($p) => $p->getFilename() === 'CTPS.pdf')->getDisposition())->toBe('attachment');

    // A thread of its own with the new recipient, holding our own copies.
    $forward = Message::find($response->json('sent_message.id'));
    expect($forward->conversation_id)->not->toBe($conversation->id)
        ->and($forward->sent_by_user_id)->toBe($user->id)
        ->and($forward->meta['email']['forwarded']['message_id'])->toBe($original->id)
        ->and($forward->meta['email']['attachments'])->toHaveCount(2);

    foreach ($forward->meta['email']['attachments'] as $attachment) {
        expect($attachment['path'])->not->toStartWith('media/1/');
        Storage::disk('local')->assertExists($attachment['path']);
    }
    expect(Storage::disk('local')->get($forward->meta['email']['html_path']))->toContain('Mensagem encaminhada');
});

test('an attachment that is no longer on disk is refused by name unless left out', function () {
    $this->withoutMiddleware();
    [, $conversation, $original, $transport] = forwardFixture();

    $this->postJson("/api/conversations/{$conversation->id}/messages/{$original->id}/forward", [
        'to' => 'rh@empresa.com',
    ])->assertUnprocessable()->assertJsonValidationErrors(['skip_attachments']);

    expect($transport->messages)->toBeEmpty()
        // No empty thread left behind for the recipient.
        ->and(Conversation::count())->toBe(1);
});

test('a forward can leave every original file out and add new ones', function () {
    $this->withoutMiddleware();
    [, $conversation, $original, $transport] = forwardFixture();

    $this->post("/api/conversations/{$conversation->id}/messages/{$original->id}/forward", [
        'to' => 'rh@empresa.com',
        'subject' => 'Fwd: Documentos',
        'skip_attachments' => [0, 1, 2],
        'attachments' => [UploadedFile::fake()->createWithContent('extra.txt', 'novo')],
    ], ['Accept' => 'application/json'])->assertCreated();

    expect($transport->messages[0]->getSubject())->toBe('Fwd: Documentos')
        ->and(collect($transport->messages[0]->getAttachments())->map->getFilename()->all())->toBe(['extra.txt']);
});

test('only e-mails can be forwarded, and only by someone with the mailbox', function () {
    $this->withoutMiddleware();
    [, $conversation, $original] = forwardFixture();

    $note = $conversation->messages()->create([
        'sender_type' => SenderType::Outgoing,
        'message_type' => MessageType::Info,
        'body' => 'note',
        'sent_at' => now(),
    ]);
    $this->postJson("/api/conversations/{$conversation->id}/messages/{$note->id}/forward", ['to' => 'rh@empresa.com'])
        ->assertStatus(422)->assertJsonPath('code', 'not_an_email');

    $stranger = User::factory()->create(['tenant_id' => $conversation->connection->tenant_id]);
    Sanctum::actingAs($stranger);

    $this->postJson("/api/conversations/{$conversation->id}/messages/{$original->id}/forward", ['to' => 'rh@empresa.com'])
        ->assertNotFound();
});
