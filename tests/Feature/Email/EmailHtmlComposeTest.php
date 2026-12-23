<?php

use App\Enums\Broadcast\ContentType;
use App\Enums\Broadcast\RecipientStatus;
use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Jobs\RunBroadcastJob;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\User;
use App\Services\Broadcast\BroadcastSender;
use App\Services\Email\EmailHtml;
use App\Services\Email\EmailSmtpTransportFactory;
use App\Services\Media\MediaStorage;
use App\Services\Message\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\BroadcastFixtures;
use Tests\Support\SesFixtures;

/*
 * E-mail written in the dashboard's rich editor: sent as HTML with a text part
 * derived from it, cleaned on the way in, and reachable from the CRM — the
 * "To" box suggests customers with an address, and a customer selection can be
 * e-mailed as a campaign.
 */

uses(RefreshDatabase::class);

class HtmlComposeTransport implements TransportInterface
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
        return 'html-compose://smtp';
    }
}

class HtmlComposeTransportFactory extends EmailSmtpTransportFactory
{
    public function __construct(public readonly HtmlComposeTransport $transport) {}

    public function make(array $credentials, string $password): TransportInterface
    {
        return $this->transport;
    }
}

function htmlComposeTransport(): HtmlComposeTransport
{
    $transport = new HtmlComposeTransport;
    app()->instance(EmailSmtpTransportFactory::class, new HtmlComposeTransportFactory($transport));

    return $transport;
}

function htmlComposeMailbox(User $user): Connection
{
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id,
        'channel' => Channel::Email,
        'name' => 'Comercial',
        'status' => ConnectionStatus::Active,
        'credentials' => [
            'email' => 'vendas@example.com',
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

    return $connection;
}

beforeEach(function () {
    Storage::fake('local');
});

test('the sanitizer keeps formatting and drops what can run or fetch', function () {
    $clean = EmailHtml::sanitize(
        '<p style="text-align: center; position: fixed; color: #c00">Olá <strong>Ana</strong></p>'
        .'<script>alert(1)</script>'
        .'<img src="https://cdn.example.com/a.png" onerror="x()" style="width: 200px; background: url(https://evil.example)">'
        .'<p></p><a href="javascript:alert(1)">x</a><a href="https://example.com">site</a><p></p>'
    );

    expect($clean)->toContain('<strong>Ana</strong>')
        ->toContain('text-align: center; color: #c00')
        ->toContain('style="width: 200px"')
        ->toContain('target="_blank"')
        // The editor's blank line keeps its height; a trailing one is dropped.
        ->toContain('<p><br /></p><a')
        ->not->toEndWith('<p><br /></p>')
        ->not->toContain('script')
        ->not->toContain('position')
        ->not->toContain('onerror')
        ->not->toContain('url(')
        ->not->toContain('javascript');

    expect(EmailHtml::sanitize('<p></p><p>  </p>'))->toBeNull()
        ->and(EmailHtml::toText('<p>Veja <a href="https://example.com/x">a proposta</a></p><ul><li>um</li><li>dois</li></ul>'))
        ->toBe("Veja a proposta (https://example.com/x)\n- um\n- dois")
        // The editor wraps each list item's text in a paragraph.
        ->and(EmailHtml::toText('<ul><li><p>um</p></li><li><p>dois</p></li></ul>'))->toBe("- um\n- dois");
});

test('a composed HTML e-mail leaves with both parts and keeps its HTML for the thread', function () {
    $transport = htmlComposeTransport();
    $user = BroadcastFixtures::user();
    $connection = htmlComposeMailbox($user);

    $response = $this->actingAs($user)->postJson('/api/conversations/compose-email', [
        'connection_id' => $connection->id,
        'to' => 'Maya@Example.com',
        'name' => 'Maya Lestari',
        'subject' => 'Apresentação',
        'html' => '<p>Olá <strong>Maya</strong>,</p><p>segue a <a href="https://example.com/deck">apresentação</a>.</p>',
    ])->assertCreated();

    /** @var Email $sent */
    $sent = $transport->messages[0];

    expect($sent->getHtmlBody())->toContain('<strong>Maya</strong>')
        ->toContain('<!DOCTYPE html>')
        ->and($sent->getTextBody())->toBe("Olá Maya,\nsegue a apresentação (https://example.com/deck).");

    $message = $response->json('sent_message');
    expect($message['body'])->toBe("Olá Maya,\nsegue a apresentação (https://example.com/deck).")
        ->and($message['meta']['email']['has_html'])->toBeTrue();

    $path = Conversation::find($response->json('data.id'))->messages()->first()->meta['email']['html_path'];
    // The dashboard's reader drops the <head>, so the kept copy repeats the
    // paragraph rule inside the body; the mail itself does not carry it.
    expect(MediaStorage::disk()->get($path))->toContain('<strong>Maya</strong>')
        ->toContain('<div class="pingly-mail"><style>.pingly-mail p{margin:0}')
        ->and($sent->getHtmlBody())->not->toContain('pingly-mail');

    // The contact is named after the person, not after the address.
    expect(Contact::where('external_id', 'maya@example.com')->value('name'))->toBe('Maya Lestari');
});

test('an HTML reply quotes the original as text below the new part', function () {
    $transport = htmlComposeTransport();
    $user = BroadcastFixtures::user();
    $connection = htmlComposeMailbox($user);
    $contact = BroadcastFixtures::contact($user, 'cliente@example.com', 'Cliente', Channel::Email);
    $conversation = Conversation::create([
        'contact_id' => $contact->id,
        'connection_id' => $connection->id,
        'user_id' => $user->id,
        'external_id' => 'email:thread-html',
        'status' => ConversationStatus::Active,
    ]);
    $original = $conversation->messages()->create([
        'external_id' => 'orig@example.com',
        'sender_type' => SenderType::Incoming,
        'message_type' => MessageType::Text,
        'body' => "Quero <saber> o preço",
        'sent_at' => now()->subHour(),
        'meta' => ['email' => ['subject' => 'Preço', 'from' => 'cliente@example.com', 'message_id' => 'orig@example.com']],
    ]);

    $message = (new MessageService)->sendMessage($conversation, [
        'html' => '<p>Custa <em>R$ 10</em>.</p>',
        'replied_message_id' => $original->id,
    ]);

    /** @var Email $sent */
    $sent = $transport->messages[0];

    expect($message->body)->toBe('Custa R$ 10.')
        ->and($sent->getHtmlBody())->toContain('<em>R$ 10</em>')
        ->toContain('<blockquote>Quero &lt;saber&gt; o preço</blockquote>')
        ->and($sent->getTextBody())->toContain('> Quero <saber> o preço')
        ->and(MediaStorage::disk()->get($message->meta['email']['html_path']))->not->toContain('blockquote>Quero');
});

test('the To box suggests CRM customers with an address and people already e-mailed, once each', function () {
    $user = BroadcastFixtures::user(['customers.view']);
    $connection = htmlComposeMailbox($user);

    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Maya Lestari', 'email' => 'maya@example.com']);
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Sem Email', 'phone' => '5511999990000']);
    // The same address as Maya, already e-mailed: one row, Maya's name.
    BroadcastFixtures::contact($user, 'maya@example.com', 'maya@example.com', Channel::Email)
        ->connections()->syncWithoutDetaching([$connection->id]);
    BroadcastFixtures::contact($user, 'rudi@example.com', 'Rudi', Channel::Email)
        ->connections()->syncWithoutDetaching([$connection->id]);

    $rows = $this->actingAs($user)->getJson('/api/email/recipients')->assertOk()->json('data');

    expect(collect($rows)->pluck('email')->sort()->values()->all())->toBe(['maya@example.com', 'rudi@example.com'])
        ->and(collect($rows)->firstWhere('email', 'maya@example.com')['name'])->toBe('Maya Lestari');

    $found = $this->actingAs($user)->getJson('/api/email/recipients?q=rud')->json('data');
    expect(collect($found)->pluck('email')->all())->toBe(['rudi@example.com']);
});

test('without customers.view the To box never lists CRM customers', function () {
    $user = BroadcastFixtures::user([]);
    htmlComposeMailbox($user);
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Maya', 'email' => 'maya@example.com']);

    $this->actingAs($user)->getJson('/api/email/recipients')->assertOk()->assertJsonCount(0, 'data');
});

test('e-mailing a customer selection starts a campaign to those with an address, personalised and escaped', function () {
    Queue::fake();
    $user = BroadcastFixtures::user(['broadcasts.view', 'broadcasts.create', 'broadcasts.send', 'customers.view']);
    $connection = htmlComposeMailbox($user);
    // Campaigns only leave through SES, from a verified domain.
    SesFixtures::ready($user->tenant_id);

    $maya = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Maya & <Co>', 'email' => 'maya@example.com']);
    $rudi = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Rudi', 'email' => 'RUDI@example.com']);
    $phoneOnly = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Só Telefone', 'phone' => '5511999990000']);

    $response = $this->actingAs($user)->postJson('/api/broadcasts/customers', [
        'connection_id' => $connection->id,
        'subject' => 'Nossa apresentação',
        'html' => '<p>Olá {{contact.first_name}}, <script>x</script>veja.</p><p>Para: {{contact.name}}</p>',
        'ids' => [$maya->id, $rudi->id, $phoneOnly->id],
    ])->assertCreated();

    expect($response->json('meta.recipients'))->toBe(2)
        ->and($response->json('meta.without_email'))->toBe(1);

    $broadcast = Broadcast::findOrFail($response->json('data.id'));
    expect($broadcast->content_type)->toBe(ContentType::Email)
        ->and($broadcast->payload['html'])->not->toContain('script')
        ->and($broadcast->payload['body'])->toBe("Olá {{contact.first_name}}, veja.\nPara: {{contact.name}}");
    Queue::assertPushed(RunBroadcastJob::class);

    // Deliver Maya's mail: the name lands escaped in the HTML.
    $transport = SesFixtures::mailer();
    $recipient = BroadcastRecipient::where('broadcast_id', $broadcast->id)->where('address', 'maya@example.com')->firstOrFail();
    app(BroadcastSender::class)->send($broadcast, $recipient);

    /** @var Email $sent */
    $sent = $transport->messages[0];
    expect($recipient->fresh()->status)->toBe(RecipientStatus::Sent)
        ->and($sent->getHtmlBody())->toContain('Olá Maya, veja.')
        ->and($sent->getHtmlBody())->toContain('Para: Maya &amp; &lt;Co&gt;')
        ->and($sent->getHtmlBody())->not->toContain('<Co>')
        ->and($sent->getSubject())->toBe('Nossa apresentação');
});

test('a selection with no address at all is refused before a campaign exists', function () {
    Queue::fake();
    $user = BroadcastFixtures::user(['broadcasts.create', 'broadcasts.send', 'customers.view']);
    $connection = htmlComposeMailbox($user);
    // Campaigns only leave through SES, from a verified domain.
    SesFixtures::ready($user->tenant_id);
    $phoneOnly = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Só Telefone', 'phone' => '5511999990000']);

    $this->actingAs($user)->postJson('/api/broadcasts/customers', [
        'connection_id' => $connection->id,
        'subject' => 'Oi',
        'html' => '<p>Oi</p>',
        'ids' => [$phoneOnly->id],
    ])->assertStatus(422)->assertJsonValidationErrors('ids');

    expect(Broadcast::count())->toBe(0);
});

test('an e-mail campaign drafted with HTML stores the text part derived from it', function () {
    $user = BroadcastFixtures::user();
    $connection = htmlComposeMailbox($user);
    // Campaigns only leave through SES, from a verified domain.
    SesFixtures::ready($user->tenant_id);

    $response = $this->actingAs($user)->postJson('/api/broadcasts', [
        'name' => 'Novidades',
        'connection_id' => $connection->id,
        'content_type' => 'email',
        'payload' => ['subject' => 'Novidades', 'html' => '<p>Linha <b>um</b></p><p>Linha dois</p>'],
        'manual_recipients' => [['address' => 'a@example.com']],
    ])->assertCreated();

    expect(Broadcast::find($response->json('data.id'))->payload['body'])->toBe("Linha um\nLinha dois");
});

/*
 * HTML the person wrote or uploaded (html_format = html): a whole document,
 * cleaned by wider rules than the editor's subset.
 */

const DESIGNED_EMAIL = <<<'HTML'
<!DOCTYPE html><html><head><title>Oferta</title>
<style>.btn{background:#0a7;color:#fff} td > p{margin:0} .x{background:url(data:image/png;base64,AA)} @import url(https://evil.example/a.css); .y{position:fixed}</style>
</head>
<body bgcolor="#f4f4f4" style="font-family: 'Helvetica Neue', Arial" onload="alert(1)">
<table width="600" cellpadding="0" cellspacing="0" align="center" style="border-collapse:collapse; position:fixed">
<tr><td valign="top" style="padding:24px"><h1 class="btn">Olá {{contact.first_name}}</h1>
<img src="https://cdn.example.com/logo.png" width="120" alt="logo"><img src="data:image/png;base64,AAAA">
<a href="javascript:alert(1)">mau</a> <a href="https://pingly.com.br">site</a>
<script>alert(1)</script><iframe src="https://x.example"></iframe><form><input name="cpf"></form>
</td></tr></table></body></html>
HTML;

test('an uploaded HTML document keeps its layout and loses what runs, submits or escapes its box', function () {
    $doc = EmailHtml::clean(DESIGNED_EMAIL, EmailHtml::FORMAT_HTML);

    expect($doc)->toStartWith('<!DOCTYPE html>')
        // Layout: tables, old attributes, head styles and the body's own look.
        ->toContain('<table width="600" cellpadding="0" cellspacing="0" align="center"')
        ->toContain('<td valign="top" style="padding: 24px">')
        ->toContain('.btn{background:#0a7;color:#fff} td > p{margin:0}')
        ->toContain('<body style="background-color: #f4f4f4; font-family:')
        ->toContain('<img src="https://cdn.example.com/logo.png"')
        ->toContain('href="https://pingly.com.br"')
        // Gone: code, forms, frames, data: images, imports, fixed positioning.
        ->not->toContain('script')
        ->not->toContain('onload')
        ->not->toContain('iframe')
        ->not->toContain('<form')
        ->not->toContain('<input')
        ->not->toContain('data:')
        ->not->toContain('@import')
        ->not->toContain('javascript')
        ->not->toContain('position: fixed')
        ->not->toContain('position:fixed')
        ->not->toContain('<title>');

    expect(EmailHtml::toText($doc))->toBe("Olá {{contact.first_name}}\n\nmau site (https://pingly.com.br)")
        ->and(EmailHtml::clean('<script>x</script><p> </p>', EmailHtml::FORMAT_HTML))->toBeNull()
        // A fragment without <html> or <body> becomes a document too, in the
        // editor's font rather than the client's default serif.
        ->and(EmailHtml::clean('<p>Oi</p>', EmailHtml::FORMAT_HTML))
        ->toContain('<body style="font-family: Arial, Helvetica, sans-serif"><p>Oi</p></body>');
});

test('composing in HTML mode sends the document as it is, tokens filled and escaped', function () {
    $transport = htmlComposeTransport();
    $user = BroadcastFixtures::user();
    $connection = htmlComposeMailbox($user);

    $response = $this->actingAs($user)->postJson('/api/conversations/compose-email', [
        'connection_id' => $connection->id,
        'to' => 'maya@example.com',
        'name' => '<Maya> Lestari',
        'subject' => 'Oferta',
        'html' => DESIGNED_EMAIL,
        'html_format' => 'html',
    ])->assertCreated();

    /** @var Email $sent */
    $sent = $transport->messages[0];
    expect($sent->getHtmlBody())->toContain('<style>.btn{background:#0a7')
        ->toContain('<h1 class="btn">Olá &lt;Maya&gt;</h1>')
        ->not->toContain('pingly-mail')
        ->not->toContain('script')
        ->and($sent->getTextBody())->toBe("Olá <Maya>\n\nmau site (https://pingly.com.br)");

    // The kept copy carries the head's rules inside the body, where the reader keeps them.
    $path = Conversation::find($response->json('data.id'))->messages()->first()->meta['email']['html_path'];
    expect(MediaStorage::disk()->get($path))
        ->toContain('<div class="pingly-mail" style="background-color: #f4f4f4;')
        ->toContain('<style>.btn{background:#0a7');
});

test('an HTML reply puts the quoted original inside the document body', function () {
    $transport = htmlComposeTransport();
    $user = BroadcastFixtures::user();
    $connection = htmlComposeMailbox($user);
    $contact = BroadcastFixtures::contact($user, 'cliente@example.com', 'Cliente', Channel::Email);
    $conversation = Conversation::create([
        'connection_id' => $connection->id,
        'contact_id' => $contact->id,
        'external_id' => 'thread-html',
        'status' => ConversationStatus::Active,
        'user_id' => $user->id,
    ]);
    $conversation->messages()->create([
        'external_id' => '<orig@example.com>',
        'sender_type' => SenderType::Incoming,
        'message_type' => MessageType::Text,
        'body' => 'Quero $1 de desconto',
        'sent_at' => now(),
        'meta' => ['email' => ['subject' => 'Preço', 'message_id' => '<orig@example.com>']],
    ]);

    $this->actingAs($user)->postJson("/api/conversations/{$conversation->id}/send-message", [
        'message' => 'x',
        'html' => '<html><body><table><tr><td>Segue a proposta</td></tr></table></body></html>',
        'html_format' => 'html',
    ])->assertOk();

    $html = $transport->messages[0]->getHtmlBody();
    expect($html)->toContain('<td>Segue a proposta</td>')
        ->toContain('Quero $1 de desconto')
        ->toEndWith('</body></html>');
    expect(strpos($html, 'Quero'))->toBeGreaterThan(strpos($html, 'Segue a proposta'));
});

test('a template, a campaign and the preview keep the HTML format', function () {
    Queue::fake();
    $user = BroadcastFixtures::user(['broadcasts.view', 'broadcasts.create', 'broadcasts.send', 'customers.view']);
    $connection = htmlComposeMailbox($user);
    // Campaigns only leave through SES, from a verified domain.
    SesFixtures::ready($user->tenant_id);

    $template = $this->actingAs($user)->postJson('/api/email/templates', [
        'name' => 'Oferta', 'html' => DESIGNED_EMAIL, 'format' => 'html', 'scope' => 'personal',
    ])->assertCreated()->json('data');
    expect($template['format'])->toBe('html')
        ->and($template['html'])->toContain('<table width="600"')
        ->and($template['html'])->not->toContain('script');

    $preview = $this->actingAs($user)->postJson('/api/email/html-preview', ['html' => DESIGNED_EMAIL])->assertOk()->json('data');
    expect($preview['html'])->toContain('<table width="600"')->not->toContain('iframe')
        ->and($preview['text'])->toContain('Olá {{contact.first_name}}');

    $maya = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Maya', 'email' => 'maya@example.com']);
    $response = $this->actingAs($user)->postJson('/api/broadcasts/customers', [
        'connection_id' => $connection->id,
        'subject' => 'Oferta',
        'html' => DESIGNED_EMAIL,
        'html_format' => 'html',
        'ids' => [$maya->id],
    ])->assertCreated();

    $broadcast = Broadcast::findOrFail($response->json('data.id'));
    expect($broadcast->payload['html_format'])->toBe('html');

    $transport = SesFixtures::mailer();
    $recipient = BroadcastRecipient::where('broadcast_id', $broadcast->id)->firstOrFail();
    app(BroadcastSender::class)->send($broadcast, $recipient);

    expect($transport->messages[0]->getHtmlBody())->toContain('<style>.btn{background:#0a7')
        ->toContain('<h1 class="btn">Olá Maya</h1>');
});
