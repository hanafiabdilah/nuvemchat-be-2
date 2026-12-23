<?php

use App\Enums\Broadcast\ContentType;
use App\Enums\Broadcast\RecipientStatus;
use App\Enums\Broadcast\Status;
use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Enums\Conversation\Status as ConversationStatus;
use App\Enums\Credit\CreditTransactionType;
use App\Jobs\RunBroadcastJob;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CreditTransaction;
use App\Models\EmailSendingDomain;
use App\Models\EmailSuppression;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Broadcast\BroadcastSender;
use App\Services\Credits\CreditService;
use App\Services\Email\EmailInboxSynchronizer;
use App\Services\Email\EmailSmtpTransportFactory;
use App\Services\Email\Ses\CampaignEmailPricing;
use App\Services\Email\Ses\SesConfig;
use App\Services\Email\Ses\SesEventProcessor;
use App\Services\Email\Ses\SesGateway;
use App\Services\Email\Ses\SesReputationGuard;
use App\Services\Email\Ses\SnsMessageVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\BroadcastFixtures;

/*
 * E-mail campaigns through the platform's Amazon SES account: the road a
 * campaign takes, who pays for each e-mail (plan allowance, then the balance
 * in blocks), the unsubscribe link, and the SES events that come back.
 */

uses(RefreshDatabase::class);

class SesFakeGateway extends SesGateway
{
    /** @var list<array{from: string, to: string, raw: string, tags: array<string, string>}> */
    public array $sent = [];

    public string $identityStatus = 'verified';

    public array $account = [
        'sending_enabled' => true,
        'production_access' => true,
        'enforcement_status' => 'HEALTHY',
        'max_24_hour_send' => 50000.0,
        'max_send_rate' => 14.0,
        'sent_last_24_hours' => 0.0,
    ];

    public function account(): array
    {
        return $this->account;
    }

    public function createDomainIdentity(string $domain): array
    {
        return ['tokens' => ['tok1', 'tok2', 'tok3'], 'status' => $this->identityStatus];
    }

    public function domainIdentity(string $domain): ?array
    {
        return ['tokens' => ['tok1', 'tok2', 'tok3'], 'status' => $this->identityStatus];
    }

    public function deleteDomainIdentity(string $domain): void {}

    public function sendRaw(string $from, string $to, string $raw, array $tags = []): string
    {
        $this->sent[] = compact('from', 'to', 'raw', 'tags');

        return 'ses-msg-'.count($this->sent);
    }
}

class SesSmtpTransport implements TransportInterface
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
        return 'ses-test://smtp';
    }
}

class SesSmtpFactory extends EmailSmtpTransportFactory
{
    public function __construct(public readonly SesSmtpTransport $transport) {}

    public function make(array $credentials, string $password): TransportInterface
    {
        return $this->transport;
    }
}

function sesFake(): SesFakeGateway
{
    $fake = new SesFakeGateway;
    app()->instance(SesGateway::class, $fake);

    return $fake;
}

function sesSmtp(): SesSmtpTransport
{
    $transport = new SesSmtpTransport;
    app()->instance(EmailSmtpTransportFactory::class, new SesSmtpFactory($transport));

    return $transport;
}

function sesEnable(): void
{
    Setting::set(SesConfig::KEY_ACCESS_KEY_ID, 'AKIATEST');
    Setting::set(SesConfig::KEY_SECRET_ACCESS_KEY, 'secret');
    Setting::set(SesConfig::KEY_ENABLED, '1');
    Setting::set(SesConfig::KEY_SNS_TOPIC_ARN, 'arn:aws:sns:sa-east-1:123:pingly-ses-events');
}

function sesMailbox(User $user, string $address = 'news@loja.com.br'): Connection
{
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id,
        'channel' => Channel::Email,
        'name' => 'Loja Aurora',
        'status' => ConnectionStatus::Active,
        'credentials' => [
            'email' => $address,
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

function sesVerifiedDomain(User $user, string $domain = 'loja.com.br'): EmailSendingDomain
{
    return EmailSendingDomain::create([
        'tenant_id' => $user->tenant_id,
        'domain' => $domain,
        'status' => EmailSendingDomain::STATUS_VERIFIED,
        'dkim_tokens' => ['tok1', 'tok2', 'tok3'],
        'verified_at' => now(),
    ]);
}

/** A started e-mail campaign to `$addresses`. */
function sesCampaign(User $user, Connection $connection, array $addresses): Broadcast
{
    $id = test()->actingAs($user)->postJson('/api/broadcasts', [
        'name' => 'Promoção',
        'connection_id' => $connection->id,
        'content_type' => ContentType::Email->value,
        'payload' => ['subject' => 'Oferta da semana', 'body' => 'Olá {{contact.first_name}}, confira.'],
        'manual_recipients' => array_map(fn ($a) => ['address' => $a], $addresses),
        'rate_per_minute' => 600,
    ])->assertCreated()->json('data.id');

    $broadcast = Broadcast::findOrFail($id);
    app(\App\Services\Broadcast\BroadcastService::class)->start($broadcast);

    return $broadcast->fresh();
}

function sesPump(Broadcast $broadcast): void
{
    (new RunBroadcastJob($broadcast->id))->handle(app(BroadcastSender::class));
}

/** The plan allowance: billing enforced, with `$included` free e-mails a month. */
function sesAllowance(User $user, int $included): void
{
    config(['services.billing.enforce' => true]);

    test()->partialMock(\App\Services\Billing\SubscriptionGate::class, function ($mock) use ($included) {
        $mock->shouldReceive('quota')
            ->withArgs(fn ($tenant, $key) => $key === 'included_campaign_emails')
            ->andReturn($included);
    });
}

beforeEach(function () {
    Storage::fake('local');
    Cache::flush();
    // The queue is sync in tests: starting a campaign would run the pump
    // there and then. Each test pumps by hand, after setting the stage.
    \Illuminate\Support\Facades\Bus::fake([RunBroadcastJob::class]);
});

test('a campaign from a verified domain goes through SES with tags, unsubscribe headers and a footer', function () {
    sesEnable();
    $ses = sesFake();
    $smtp = sesSmtp();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    $broadcast = sesCampaign($user, $connection, ['ana@example.com', 'bruno@example.com']);

    expect($broadcast->delivery_route)->toBe('ses');

    sesPump($broadcast);

    expect($ses->sent)->toHaveCount(2)
        ->and($smtp->messages)->toBeEmpty();

    $first = $ses->sent[0];
    $recipient = BroadcastRecipient::where('broadcast_id', $broadcast->id)->orderBy('id')->first();

    expect($first['from'])->toBe('news@loja.com.br')
        ->and($first['to'])->toBe('ana@example.com')
        ->and($first['tags'])->toBe(['tenant' => (string) $user->tenant_id, 'broadcast' => (string) $broadcast->id, 'recipient' => (string) $recipient->id])
        ->and($first['raw'])->toContain('List-Unsubscribe: <')
        ->toContain('List-Unsubscribe-Post: List-Unsubscribe=One-Click')
        ->toContain('/unsubscribe/'.$recipient->id);

    expect($recipient->status)->toBe(RecipientStatus::Sent)
        ->and($recipient->provider_message_id)->toBe('ses-msg-1')
        ->and($recipient->billing)->toBe('included');

    // The thread keeps the message as written, without the footer.
    $message = $recipient->message_id ? \App\Models\Message::find($recipient->message_id) : null;
    expect($message->body)->toBe('Olá ana@example.com, confira.')
        ->and($message->meta['email']['ses_message_id'])->toBe('ses-msg-1');
});

test('a mailbox not on a verified domain cannot send campaigns at all — nothing goes out through SMTP', function () {
    sesEnable();
    $ses = sesFake();
    $smtp = sesSmtp();
    $user = BroadcastFixtures::user();
    $gmail = sesMailbox($user, 'loja.aurora@gmail.com');
    $connection = sesMailbox($user);

    $payload = fn (Connection $connection) => [
        'name' => 'Promoção',
        'connection_id' => $connection->id,
        'content_type' => ContentType::Email->value,
        'payload' => ['subject' => 'Oferta', 'body' => 'Olá'],
        'manual_recipients' => [['address' => 'ana@example.com']],
    ];

    // Refused when created, with the reason on the mailbox field.
    $this->actingAs($user)->postJson('/api/broadcasts', $payload($gmail))
        ->assertStatus(422)
        ->assertJsonValidationErrors('connection_id');
    expect(Broadcast::count())->toBe(0);

    // A draft whose domain lost its verification is refused at start.
    $domain = sesVerifiedDomain($user);
    $id = $this->actingAs($user)->postJson('/api/broadcasts', $payload($connection))->assertCreated()->json('data.id');
    $domain->update(['status' => EmailSendingDomain::STATUS_FAILED]);

    expect(fn () => app(\App\Services\Broadcast\BroadcastService::class)->start(Broadcast::findOrFail($id)))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    // A campaign started over SMTP before campaigns became SES-only stops at
    // its next batch instead of carrying on.
    $domain->update(['status' => EmailSendingDomain::STATUS_VERIFIED]);
    $old = Broadcast::findOrFail($id);
    $old->update(['status' => Status::Running, 'delivery_route' => 'smtp']);
    sesPump($old);

    expect($old->fresh()->status)->toBe(Status::Paused)
        ->and($old->fresh()->error)->toContain('verified domain')
        ->and($ses->sent)->toBeEmpty()
        ->and($smtp->messages)->toBeEmpty();

    // Resumed, it goes through SES.
    app(\App\Services\Broadcast\BroadcastService::class)->resume($old->fresh());
    sesPump($old);

    expect($old->fresh()->delivery_route)->toBe('ses')
        ->and($ses->sent)->toHaveCount(1)
        ->and($smtp->messages)->toBeEmpty();
});

test('a scheduled campaign whose domain is not verified waits paused instead of failing', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    $domain = sesVerifiedDomain($user);

    $id = $this->actingAs($user)->postJson('/api/broadcasts', [
        'name' => 'Agendada',
        'connection_id' => $connection->id,
        'content_type' => ContentType::Email->value,
        'payload' => ['subject' => 'Oferta', 'body' => 'Olá'],
        'manual_recipients' => [['address' => 'ana@example.com']],
    ])->assertCreated()->json('data.id');

    Broadcast::whereKey($id)->update(['status' => Status::Scheduled, 'scheduled_at' => now()->subMinute()]);
    $domain->update(['status' => EmailSendingDomain::STATUS_PENDING]);

    $this->artisan('broadcasts:tick')->assertSuccessful();

    expect(Broadcast::find($id)->status)->toBe(Status::Paused)
        ->and(Broadcast::find($id)->error)->toContain('verified domain');
});

test('the plan allowance is used first, then a block is bought from the balance', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);
    $tenant = Tenant::find($user->tenant_id);
    app(CreditService::class)->adjust($tenant, 1000, 'test');

    $broadcast = sesCampaign($user, $connection, ['a@example.com', 'b@example.com', 'c@example.com']);
    sesAllowance($user, 2);
    sesPump($broadcast);

    $billing = BroadcastRecipient::where('broadcast_id', $broadcast->id)->orderBy('id')->pluck('billing')->all();
    expect($billing)->toBe(['included', 'included', 'paid']);

    $price = CampaignEmailPricing::blockPriceFor($tenant->fresh());
    $debit = CreditTransaction::where('tenant_id', $tenant->id)->where('type', CreditTransactionType::EmailSend)->get();

    expect($price)->toBe(180) // US$0.16 (SES Essentials) + 100% markup, at R$5.60
        ->and($debit)->toHaveCount(1)
        ->and($debit->first()->amount_cents)->toBe(-180)
        ->and($debit->first()->reference)->toBe("email:block:{$tenant->id}:1")
        ->and($tenant->fresh()->email_prepaid_remaining)->toBe(999);
});

test('without balance for the next block the campaign pauses and nobody is lost', function () {
    sesEnable();
    $ses = sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    $broadcast = sesCampaign($user, $connection, ['a@example.com', 'b@example.com', 'c@example.com']);
    sesAllowance($user, 1);
    sesPump($broadcast);

    $broadcast->refresh();

    expect($ses->sent)->toHaveCount(1)
        ->and($broadcast->status)->toBe(Status::Paused)
        ->and($broadcast->error)->toContain('Not enough balance')
        ->and(BroadcastRecipient::where('broadcast_id', $broadcast->id)->where('status', RecipientStatus::Pending)->count())->toBe(2)
        ->and(BroadcastRecipient::where('broadcast_id', $broadcast->id)->where('status', RecipientStatus::Pending)->sum('attempts'))->toEqual(0);

    // Topping up and resuming reaches the rest.
    app(CreditService::class)->adjust(Tenant::find($user->tenant_id), 1000, 'test');
    app(\App\Services\Broadcast\BroadcastService::class)->resume($broadcast->fresh());
    sesPump($broadcast);

    expect($ses->sent)->toHaveCount(3)
        ->and($broadcast->fresh()->status)->toBe(Status::Completed);
});

test('a failed send gives its allowance back', function () {
    sesEnable();
    $ses = new class extends SesFakeGateway
    {
        public function sendRaw(string $from, string $to, string $raw, array $tags = []): string
        {
            throw new \Aws\Exception\AwsException('rejected', new \Aws\Command('SendEmail'), ['code' => 'MessageRejected', 'message' => 'Email address is on a list']);
        }
    };
    app()->instance(SesGateway::class, $ses);
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    $broadcast = sesCampaign($user, $connection, ['a@example.com']);
    sesAllowance($user, 5);
    sesPump($broadcast);

    expect(BroadcastRecipient::where('broadcast_id', $broadcast->id)->value('status'))->toBe(RecipientStatus::Failed)
        ->and(\App\Models\EmailUsagePeriod::where('tenant_id', $user->tenant_id)->value('included_used'))->toBe(0);
});

test('attachments are billed per GB from the balance, even when the e-mails are free', function () {
    sesEnable();
    $ses = sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);
    $tenant = Tenant::find($user->tenant_id);

    // A 20 MB catalogue (the row's size is what is billed; the bytes on
    // disk only need to exist).
    $asset = \Tests\Support\GalleryFixtures::asset($tenant, 20 * 1024 * 1024);
    Storage::disk((string) config('gallery.disk', 'local'))->put($asset->path, 'jpeg-bytes');

    $id = $this->actingAs($user)->postJson('/api/broadcasts', [
        'name' => 'Catálogo',
        'connection_id' => $connection->id,
        'content_type' => ContentType::Email->value,
        'payload' => ['subject' => 'Catálogo', 'body' => 'Segue o catálogo.', 'gallery_attachments' => [$asset->id]],
        'manual_recipients' => [['address' => 'a@example.com'], ['address' => 'b@example.com'], ['address' => 'c@example.com']],
        'rate_per_minute' => 600,
    ])->assertCreated()->json('data.id');
    $broadcast = Broadcast::findOrFail($id);
    app(\App\Services\Broadcast\BroadcastService::class)->start($broadcast);
    sesAllowance($user, 100);

    // No balance: the e-mails are covered by the plan, their attachments are
    // not, and nothing is taken — the e-mail's allowance goes back with it.
    sesPump($broadcast);

    expect($ses->sent)->toBeEmpty()
        ->and($broadcast->fresh()->status)->toBe(Status::Paused)
        ->and((int) \App\Models\EmailUsagePeriod::where('tenant_id', $tenant->id)->value('included_used'))->toBe(0);

    app(CreditService::class)->adjust($tenant, 1000, 'test');
    app(\App\Services\Broadcast\BroadcastService::class)->resume($broadcast->fresh());
    sesPump($broadcast);

    $debits = CreditTransaction::where('tenant_id', $tenant->id)->where('type', CreditTransactionType::EmailSend)->get();

    expect($ses->sent)->toHaveCount(3)
        ->and(CampaignEmailPricing::dataBlockPriceFor($tenant->fresh()))->toBe(135) // US$0.12 × 2 × R$5.60 = R$1.344
        ->and($debits)->toHaveCount(1) // one gigabyte, bought once for three 20 MB e-mails
        ->and($debits->first()->amount_cents)->toBe(-135)
        ->and($debits->first()->reference)->toBe("email:data:{$tenant->id}:1")
        ->and($tenant->fresh()->email_attachment_bytes_remaining)->toBe(CampaignEmailPricing::DATA_BLOCK_BYTES - 3 * 20 * 1024 * 1024)
        ->and(\App\Models\EmailUsagePeriod::where('tenant_id', $tenant->id)->value('attachment_bytes'))->toBe(3 * 20 * 1024 * 1024)
        ->and(BroadcastRecipient::where('broadcast_id', $broadcast->id)->pluck('billing')->unique()->all())->toBe(['included']);
});

test('a failed send gives its attachment data back', function () {
    sesEnable();
    $ses = new class extends SesFakeGateway
    {
        public function sendRaw(string $from, string $to, string $raw, array $tags = []): string
        {
            throw new \Aws\Exception\AwsException('rejected', new \Aws\Command('SendEmail'), ['code' => 'MessageRejected', 'message' => 'Email address is on a list']);
        }
    };
    app()->instance(SesGateway::class, $ses);
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);
    $tenant = Tenant::find($user->tenant_id);
    Tenant::query()->whereKey($tenant->id)->update(['email_attachment_bytes_remaining' => 50 * 1024 * 1024]);

    $asset = \Tests\Support\GalleryFixtures::asset($tenant, 10 * 1024 * 1024);
    Storage::disk((string) config('gallery.disk', 'local'))->put($asset->path, 'jpeg-bytes');

    $id = $this->actingAs($user)->postJson('/api/broadcasts', [
        'name' => 'Catálogo',
        'connection_id' => $connection->id,
        'content_type' => ContentType::Email->value,
        'payload' => ['subject' => 'Catálogo', 'body' => 'Segue.', 'gallery_attachments' => [$asset->id]],
        'manual_recipients' => [['address' => 'a@example.com']],
        'rate_per_minute' => 600,
    ])->assertCreated()->json('data.id');
    $broadcast = Broadcast::findOrFail($id);
    app(\App\Services\Broadcast\BroadcastService::class)->start($broadcast);
    sesAllowance($user, 5);
    sesPump($broadcast);

    expect(BroadcastRecipient::where('broadcast_id', $broadcast->id)->value('status'))->toBe(RecipientStatus::Failed)
        ->and($tenant->fresh()->email_attachment_bytes_remaining)->toBe(50 * 1024 * 1024)
        ->and(\App\Models\EmailUsagePeriod::where('tenant_id', $tenant->id)->value('attachment_bytes'))->toBe(0);
});

test('a hard-bounced or unsubscribed address is skipped before anything is paid for', function () {
    sesEnable();
    $ses = sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    EmailSuppression::create(['tenant_id' => null, 'address' => 'gone@example.com', 'reason' => EmailSuppression::HARD_BOUNCE]);
    EmailSuppression::create(['tenant_id' => $user->tenant_id, 'address' => 'stop@example.com', 'reason' => EmailSuppression::UNSUBSCRIBE]);

    $broadcast = sesCampaign($user, $connection, ['gone@example.com', 'stop@example.com', 'ok@example.com']);
    sesPump($broadcast);

    expect($ses->sent)->toHaveCount(1)
        ->and($broadcast->fresh()->skipped_count)->toBe(2);
});

test('SES events update the recipient and the campaign once each', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);
    BroadcastFixtures::contact($user, 'a@example.com', 'Ana', Channel::Email);

    $broadcast = sesCampaign($user, $connection, ['a@example.com', 'b@example.com']);
    sesPump($broadcast);

    [$ana, $bruno] = BroadcastRecipient::where('broadcast_id', $broadcast->id)->orderBy('id')->get()->all();
    $event = fn (string $type, BroadcastRecipient $r, array $extra = []) => array_merge([
        'eventType' => $type,
        'mail' => [
            'messageId' => $r->provider_message_id,
            'tags' => ['tenant' => [(string) $user->tenant_id], 'broadcast' => [(string) $broadcast->id], 'recipient' => [(string) $r->id]],
        ],
    ], $extra);

    $processor = app(SesEventProcessor::class);
    $processor->handle($event('Delivery', $ana));
    $processor->handle($event('Open', $ana));
    $processor->handle($event('Open', $ana));
    $processor->handle($event('Click', $ana));
    $processor->handle($event('Bounce', $bruno, ['bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'b@example.com', 'diagnosticCode' => 'smtp; 550 no such user']]]]));
    $processor->handle($event('Complaint', $ana, ['complaint' => ['complaintFeedbackType' => 'abuse']]));

    $broadcast->refresh();
    $ana->refresh();

    expect($broadcast->delivered_count)->toBe(1)
        ->and($broadcast->opened_count)->toBe(1)
        ->and($broadcast->clicked_count)->toBe(1)
        ->and($broadcast->bounced_count)->toBe(1)
        ->and($broadcast->complained_count)->toBe(1)
        ->and($ana->open_count)->toBe(2)
        ->and($bruno->fresh()->bounce_type)->toBe('permanent');

    // A hard bounce is for everyone; a complaint is this workspace's, and the
    // contact stops getting campaigns.
    expect(EmailSuppression::where('address', 'b@example.com')->whereNull('tenant_id')->exists())->toBeTrue()
        ->and(EmailSuppression::where('address', 'a@example.com')->where('tenant_id', $user->tenant_id)->value('reason'))->toBe(EmailSuppression::COMPLAINT)
        ->and(Contact::where('external_id', 'a@example.com')->first()->broadcast_opted_out_at)->not->toBeNull();
});

test('a workspace whose bounce rate crosses the line stops sending through SES', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    $broadcast = Broadcast::create([
        'tenant_id' => $user->tenant_id,
        'connection_id' => $connection->id,
        'name' => 'Big',
        'status' => Status::Running,
        'content_type' => ContentType::Email,
        'payload' => ['subject' => 'x', 'body' => 'y'],
        'rate_per_minute' => 60,
        'delivery_route' => 'ses',
    ]);

    foreach (range(1, 200) as $i) {
        BroadcastRecipient::create([
            'broadcast_id' => $broadcast->id,
            'address' => "p{$i}@example.com",
            'status' => RecipientStatus::Sent,
            'provider_message_id' => "m{$i}",
            'sent_at' => now(),
        ]);
    }

    BroadcastRecipient::where('broadcast_id', $broadcast->id)->limit(12)->update(['bounced_at' => now()]);

    SesReputationGuard::evaluate($user->tenant_id);

    expect(Tenant::find($user->tenant_id)->email_sending_paused_at)->not->toBeNull()
        ->and($broadcast->fresh()->status)->toBe(Status::Paused);
});

test('the unsubscribe link asks first, and a POST — the button or the mail client — unsubscribes', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);
    BroadcastFixtures::contact($user, 'a@example.com', 'Ana', Channel::Email);

    $broadcast = sesCampaign($user, $connection, ['a@example.com']);
    sesPump($broadcast);
    $recipient = BroadcastRecipient::where('broadcast_id', $broadcast->id)->first();
    $url = \App\Services\Email\Ses\CampaignUnsubscribe::url($recipient);

    $this->get($url)->assertOk()->assertSee('Loja Aurora');
    expect($recipient->fresh()->unsubscribed_at)->toBeNull();

    $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();
    $this->post($url)->assertOk();

    expect($recipient->fresh()->unsubscribed_at)->not->toBeNull()
        ->and($broadcast->fresh()->unsubscribed_count)->toBe(1)
        ->and(EmailSuppression::where('tenant_id', $user->tenant_id)->where('address', 'a@example.com')->value('reason'))->toBe(EmailSuppression::UNSUBSCRIBE)
        ->and(Contact::where('external_id', 'a@example.com')->first()->broadcast_opted_out_at)->not->toBeNull();

    // A tampered link does nothing.
    $this->post(str_replace("/unsubscribe/{$recipient->id}", '/unsubscribe/999', $url))->assertForbidden();
});

test('the SES webhook only accepts messages signed by SNS for our topic', function () {
    sesEnable();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key), null, $key, 1);
    openssl_x509_export($cert, $pem);
    $certUrl = 'https://sns.sa-east-1.amazonaws.com/SimpleNotificationService-test.pem';
    Cache::put('sns-cert:'.sha1($certUrl), $pem, 3600);

    $sign = function (array $message) use ($key) {
        openssl_sign(SnsMessageVerifier::stringToSign($message), $signature, $key, OPENSSL_ALGO_SHA256);
        $message['Signature'] = base64_encode($signature);

        return $message;
    };

    $message = [
        'Type' => 'Notification',
        'MessageId' => 'sns-1',
        'TopicArn' => SesConfig::snsTopicArn(),
        'Message' => json_encode(['eventType' => 'Send', 'mail' => ['messageId' => 'x']]),
        'Timestamp' => now()->toIso8601String(),
        'SignatureVersion' => '2',
        'SigningCertURL' => $certUrl,
    ];

    $this->call('POST', '/webhook/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($sign($message)))->assertOk();

    // Same signature, another topic.
    $other = $sign(array_merge($message, ['MessageId' => 'sns-2', 'TopicArn' => 'arn:aws:sns:sa-east-1:999:not-ours']));
    $this->call('POST', '/webhook/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($other))->assertForbidden();

    // Tampered body.
    $tampered = $sign(array_merge($message, ['MessageId' => 'sns-3']));
    $tampered['Message'] = '{"eventType":"Bounce"}';
    $this->call('POST', '/webhook/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($tampered))->assertForbidden();

    // A certificate not served by SNS.
    expect(SnsMessageVerifier::isAmazonCertUrl('https://evil.example.com/cert.pem'))->toBeFalse()
        ->and(SnsMessageVerifier::isAmazonCertUrl('http://sns.us-east-1.amazonaws.com/x.pem'))->toBeFalse();
});

test('a reply quoting the Message-ID SES assigned lands in the campaign thread', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $connection = sesMailbox($user);
    sesVerifiedDomain($user);

    $broadcast = sesCampaign($user, $connection, ['a@example.com']);
    sesPump($broadcast);
    $recipient = BroadcastRecipient::where('broadcast_id', $broadcast->id)->first();

    $method = new ReflectionMethod(EmailInboxSynchronizer::class, 'findConversationByHeaders');
    $email = new \App\Services\Email\InboundEmail(
        uid: 1,
        messageId: 'reply-1@example.com',
        fromEmail: 'a@example.com',
        fromName: 'Ana',
        subject: 'Re: Oferta',
        to: ['news@loja.com.br'],
        cc: [],
        inReplyTo: 'ses-msg-1@sa-east-1.amazonses.com',
        references: [],
        textBody: 'quero',
        htmlBody: null,
        sentAt: now(),
    );

    $conversation = $method->invoke(app(EmailInboxSynchronizer::class), $connection, $email);

    expect($conversation?->id)->toBe($recipient->conversation_id);
});

test('sender domains: added with their DNS records, refused when free or taken', function () {
    sesEnable();
    sesFake()->identityStatus = 'pending';
    $user = BroadcastFixtures::user(['broadcasts.view', 'email-domains.manage']);

    $response = $this->actingAs($user)->postJson('/api/email-sending/domains', ['domain' => 'https://Loja.com.br/'])
        ->assertCreated();

    expect($response->json('data.domain'))->toBe('loja.com.br')
        ->and($response->json('data.status'))->toBe('pending')
        ->and($response->json('data.records.0'))->toBe([
            'type' => 'CNAME',
            'name' => 'tok1._domainkey.loja.com.br',
            'value' => 'tok1.dkim.amazonses.com',
            'required' => true,
        ]);

    $this->actingAs($user)->postJson('/api/email-sending/domains', ['domain' => 'gmail.com'])
        ->assertStatus(422)->assertJsonPath('code', 'domain_free_provider');

    $other = BroadcastFixtures::user(['broadcasts.view', 'email-domains.manage']);
    $this->actingAs($other)->postJson('/api/email-sending/domains', ['domain' => 'loja.com.br'])
        ->assertStatus(422)->assertJsonPath('code', 'domain_taken');

    // Somebody else's domain cannot be read or removed.
    $id = $response->json('data.id');
    $this->actingAs($other)->deleteJson("/api/email-sending/domains/{$id}")->assertNotFound();

    $summary = $this->actingAs($user)->getJson('/api/email-sending')->assertOk();
    expect($summary->json('data.domains'))->toHaveCount(1)
        ->and($summary->json('data.usage.block_size'))->toBe(1000);
});

function sesAdmin(): \App\Models\Admin
{
    $role = \Spatie\Permission\Models\Role::findOrCreate('super-admin', 'web');
    $role->forceFill(['is_platform' => true])->save();
    $role->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('bo.settings.manage', 'web'));

    $admin = \App\Models\Admin::factory()->create();
    $admin->assignRole($role);

    return $admin;
}

test('the back office keeps the secret and stores the topic before subscribing', function () {
    $fake = new class extends SesFakeGateway
    {
        public ?string $topicAtSubscribe = null;

        public function createTopic(): string
        {
            return 'arn:aws:sns:sa-east-1:123:pingly-ses-events';
        }

        public function setUpEvents(string $endpoint, string $topicArn): void
        {
            // The webhook must already accept the topic when SNS confirms.
            $this->topicAtSubscribe = SesConfig::snsTopicArn();
        }
    };
    app()->instance(SesGateway::class, $fake);
    $admin = sesAdmin();

    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/ses', [
        'access_key_id' => 'AKIAEXAMPLE1234',
        'secret_access_key' => 'super-secret',
        'region' => 'sa-east-1',
        'enabled' => true,
    ])->assertOk()
        ->assertJsonPath('data.access_key_id_preview', '••••1234')
        // Prices live on the Pricing page, not beside the credentials.
        ->assertJsonMissingPath('data.pricing')
        ->assertJsonMissing(['secret_access_key' => 'super-secret']);

    // Saving the region alone does not wipe the secret.
    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/ses', ['region' => 'us-east-1'])->assertOk();
    expect(SesConfig::secretAccessKey())->toBe('super-secret');

    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/ses/test')->assertOk()->assertJsonPath('data.production_access', true);

    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/ses/events')->assertOk()
        ->assertJsonPath('data.sns_topic_arn', 'arn:aws:sns:sa-east-1:123:pingly-ses-events');

    expect($fake->topicAtSubscribe)->toBe('arn:aws:sns:sa-east-1:123:pingly-ses-events');
});

test('a paused workspace can be lifted from the back office', function () {
    sesEnable();
    sesFake();
    $user = BroadcastFixtures::user();
    $tenant = Tenant::find($user->tenant_id);
    SesReputationGuard::pause($tenant, '12% bounced');

    $this->actingAs(sesAdmin(), 'sanctum')->getJson('/api/admin/ses')->assertOk()
        ->assertJsonPath('data.paused_workspaces.0.id', $tenant->id);

    $this->actingAs(sesAdmin(), 'sanctum')->postJson("/api/admin/ses/paused/{$tenant->id}/lift")->assertOk()
        ->assertJsonCount(0, 'data.paused_workspaces');

    expect($tenant->fresh()->email_sending_paused_at)->toBeNull();
});

test('sender domains follow the connected mailboxes: registered on their own, with a reason when they cannot be', function () {
    sesEnable();
    $fake = new class extends SesFakeGateway
    {
        public array $created = [];

        public function createDomainIdentity(string $domain): array
        {
            $this->created[] = $domain;

            return parent::createDomainIdentity($domain);
        }
    };
    $fake->identityStatus = 'pending';
    app()->instance(SesGateway::class, $fake);

    $user = BroadcastFixtures::user(['broadcasts.view']);
    $own = sesMailbox($user, 'news@loja.com.br');
    $sub = sesMailbox($user, 'vendas@sp.loja.com.br');
    $free = sesMailbox($user, 'loja@gmail.com');

    $other = BroadcastFixtures::user(['broadcasts.view']);
    EmailSendingDomain::query()->create(['tenant_id' => $other->tenant_id, 'domain' => 'concorrente.com', 'status' => 'verified', 'dkim_tokens' => []]);
    $taken = sesMailbox($user, 'oi@concorrente.com');

    $summary = $this->actingAs($user)->getJson('/api/email-sending')->assertOk();

    // One registration for loja.com.br: the subdomain is covered by its parent.
    expect($fake->created)->toBe(['loja.com.br'])
        ->and($summary->json('data.domains'))->toHaveCount(1)
        ->and($summary->json('data.domains.0.domain'))->toBe('loja.com.br');

    $byId = collect($summary->json('data.connections'))->keyBy('id');
    $domainId = $summary->json('data.domains.0.id');

    expect($byId[$own->id]['domain_id'])->toBe($domainId)
        ->and($byId[$sub->id]['domain_id'])->toBe($domainId)
        ->and($byId[$free->id]['problem'])->toBe('domain_free_provider')
        ->and($byId[$taken->id]['problem'])->toBe('domain_taken');

    // Reading it again registers nothing new.
    $this->actingAs($user)->getJson('/api/email-sending')->assertOk();
    expect($fake->created)->toBe(['loja.com.br']);
});
