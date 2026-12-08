<?php

use App\Enums\Connection\Channel;
use App\Enums\Connection\Status as ConnectionStatus;
use App\Jobs\ImportPhoneContacts;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\Message;
use App\Models\ParkedInboundMessage;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Connection\Proxy\ApiwayConfig;
use App\Services\Webhook\Handlers\Chat\WhatsappApiwayHandler;
use App\Services\Webhook\Handlers\Chat\WhatsappCoexistenceHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Not Event::fake(): it silences model events too, and the CRM customer
    // is created by ContactObserver. Broadcasting is the null driver here.
    Setting::set(ApiwayConfig::KEY_BASE_URL, 'https://core.test');
});

function phoneBookConnection(?Tenant $tenant = null, Channel $channel = Channel::WhatsappApiway): Connection
{
    if (! $tenant) {
        $user = User::factory()->create();
        $tenant = Tenant::create(['user_id' => $user->id]);
        $user->forceFill(['tenant_id' => $tenant->id])->save();
    }

    return Connection::create([
        'tenant_id' => $tenant->id,
        'channel' => $channel,
        'name' => 'Vendedor '.uniqid(),
        'status' => ConnectionStatus::Active,
        'credentials' => ['instance_id' => 'INST-1', 'token' => 'test-token'],
    ]);
}

/** The API Way `Contact` webhook, as the core forwards it. */
function phoneBookEvent(?string $fullName, ?string $pn = '5554999990001', ?string $lid = '123456789012345', ?string $jid = null, ?string $firstName = null): array
{
    $action = array_filter([
        'fullName' => $fullName,
        'firstName' => $firstName,
        'pnJID' => $pn ? $pn.'@s.whatsapp.net' : null,
        'lidJID' => $lid ? $lid.'@lid' : null,
        'saveOnPrimaryAddressbook' => true,
    ], fn ($value) => $value !== null);

    return [
        'type' => 'Contact',
        'event' => [
            'JID' => $jid ?? ($pn ? $pn.'@s.whatsapp.net' : $lid.'@lid'),
            'Timestamp' => '2026-12-08T10:42:11-03:00',
            'Action' => $action,
            'FromFullSync' => false,
        ],
        'instanceName' => 'inst',
        'userID' => 'u',
    ];
}

function phoneBookIncoming(string $phone, string $pushName, string $id = 'MSG-1'): array
{
    return [
        'type' => 'Message',
        'event' => [
            'Info' => [
                'ID' => $id,
                'Chat' => $phone.'@s.whatsapp.net',
                'Sender' => $phone.'@s.whatsapp.net',
                'PushName' => $pushName,
                'IsFromMe' => false,
                'IsGroup' => false,
                'Timestamp' => now()->toIso8601String(),
                'Type' => 'text',
            ],
            'Message' => ['conversation' => 'oi'],
        ],
    ];
}

function handlePhoneBook(Connection $connection, array $payload): void
{
    app(WhatsappApiwayHandler::class)->handle($connection, $payload);
}

it('creates the contact with the address-book name, on the connection, in the CRM', function () {
    $connection = phoneBookConnection();

    handlePhoneBook($connection, phoneBookEvent('Maria Silva - Cliente Centro'));

    $contact = Contact::where('tenant_id', $connection->tenant_id)->sole();
    expect($contact->external_id)->toBe('5554999990001')
        ->and($contact->name)->toBe('Maria Silva - Cliente Centro')
        ->and($contact->name_source)->toBe(Contact::NAME_SOURCE_PHONEBOOK)
        ->and($contact->lid)->toBe('123456789012345@lid')
        ->and($contact->customer?->name)->toBe('Maria Silva - Cliente Centro');

    expect(DB::table('contact_connections')->where('contact_id', $contact->id)->where('connection_id', $connection->id)->exists())->toBeTrue();
});

it('falls back to the first name, and does nothing without any name', function () {
    $connection = phoneBookConnection();

    handlePhoneBook($connection, phoneBookEvent(null, firstName: 'Maria'));
    expect(Contact::where('tenant_id', $connection->tenant_id)->value('name'))->toBe('Maria');

    // Deleted from the phone: arrives with no name, and deletes nothing here.
    handlePhoneBook($connection, phoneBookEvent(null));
    expect(Contact::where('tenant_id', $connection->tenant_id)->sole()->name)->toBe('Maria');

    handlePhoneBook($connection, phoneBookEvent(null, pn: '5554988887777', jid: '5554988887777@s.whatsapp.net'));
    expect(Contact::where('tenant_id', $connection->tenant_id)->count())->toBe(1);
});

it('keeps the address-book name when the customer writes with a push name', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['id' => 'OUT-1']])]);
    $connection = phoneBookConnection();

    handlePhoneBook($connection, phoneBookEvent('Maria Silva - Cliente Centro', lid: null));
    handlePhoneBook($connection, phoneBookIncoming('5554999990001', 'Mari 🌸'));

    expect(Contact::where('tenant_id', $connection->tenant_id)->sole()->name)->toBe('Maria Silva - Cliente Centro');
});

it('replaces a push name, and renames the customer the platform named', function () {
    $connection = phoneBookConnection();
    $contact = Contact::createFromExternalData($connection, '5554999990001', 'Mari 🌸', '5554999990001');
    expect($contact->customer->name)->toBe('Mari 🌸');

    handlePhoneBook($connection, phoneBookEvent('Maria Silva - Cliente Centro'));

    expect($contact->fresh()->name)->toBe('Maria Silva - Cliente Centro')
        ->and($contact->fresh()->customer->name)->toBe('Maria Silva - Cliente Centro');
});

it('never overwrites a name typed by a person, on the contact or the customer', function () {
    $connection = phoneBookConnection();
    $contact = Contact::createFromExternalData($connection, '5554999990001', 'Mari', '5554999990001');
    $contact->update(['name' => 'Maria (VIP)', 'name_locked' => true]);

    handlePhoneBook($connection, phoneBookEvent('Maria Silva'));
    expect($contact->fresh()->name)->toBe('Maria (VIP)');

    // A customer created by hand in the CRM and only later linked.
    $other = Contact::createFromExternalData($connection, '5554977776666', 'Zé', '5554977776666');
    $other->customer->update(['name' => 'José Pereira']);

    handlePhoneBook($connection, phoneBookEvent('Zé da Padaria', pn: '5554977776666', lid: null));

    expect($other->fresh()->name)->toBe('Zé da Padaria')
        ->and($other->fresh()->customer->name)->toBe('José Pereira');
});

it('finds the contact under the other spelling of a Brazilian mobile', function () {
    $connection = phoneBookConnection();
    $contact = Contact::createFromExternalData($connection, '555499990001', 'Mari', '555499990001');

    handlePhoneBook($connection, phoneBookEvent('Maria Silva', pn: '5554999990001'));

    expect(Contact::where('tenant_id', $connection->tenant_id)->count())->toBe(1)
        ->and($contact->fresh()->external_id)->toBe('555499990001')
        ->and($contact->fresh()->name)->toBe('Maria Silva');
});

it('resolves a lid-only entry through the alias, and never stores the lid as an identity', function () {
    $connection = phoneBookConnection();
    $contact = Contact::createFromExternalData($connection, '5554999990001', 'Mari', '5554999990001');
    $contact->update(['lid' => '123456789012345@lid']);

    handlePhoneBook($connection, phoneBookEvent('Maria Silva', pn: null));
    expect($contact->fresh()->name)->toBe('Maria Silva');

    handlePhoneBook($connection, phoneBookEvent('Desconhecido', pn: null, lid: '999999999999999'));
    expect(Contact::where('tenant_id', $connection->tenant_id)->count())->toBe(1)
        ->and(Contact::where('external_id', '999999999999999')->exists())->toBeFalse();
});

it('delivers a parked opening message once the address book ties its lid to a number', function () {
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['id' => 'OUT-1']])]);
    $connection = phoneBookConnection();

    ParkedInboundMessage::create([
        'connection_id' => $connection->id,
        'message_id' => 'PARKED-1',
        'lid' => '123456789012345@lid',
        'payload' => [
            'Info' => [
                'ID' => 'PARKED-1',
                'Chat' => '123456789012345@lid',
                'Sender' => '123456789012345@lid',
                'IsFromMe' => false,
                'IsGroup' => false,
                'Timestamp' => now()->toIso8601String(),
            ],
            'Message' => ['conversation' => 'Quero um orçamento'],
        ],
    ]);

    handlePhoneBook($connection, phoneBookEvent('Maria Silva'));

    expect(Message::where('external_id', 'PARKED-1')->exists())->toBeTrue()
        ->and(ParkedInboundMessage::where('message_id', 'PARKED-1')->value('replayed_at'))->not->toBeNull();
});

it('follows the same rules for the Coexistence address-book sync', function () {
    $connection = phoneBookConnection(channel: Channel::WhatsappOfficial);
    $contact = Contact::createFromExternalData($connection, '555499990001', 'Mari', '555499990001');

    app(WhatsappCoexistenceHandler::class)->ingestStateSync($connection, ['state_sync' => [
        ['type' => 'contact', 'action' => 'add', 'contact' => ['phone_number' => '+55 54 99999-0001', 'full_name' => 'Maria Silva']],
        ['type' => 'contact', 'action' => 'add', 'contact' => ['phone_number' => '5511912345678']],
    ]]);

    expect($contact->fresh()->name)->toBe('Maria Silva')
        ->and($contact->fresh()->name_source)->toBe(Contact::NAME_SOURCE_PHONEBOOK)
        ->and(Contact::where('tenant_id', $connection->tenant_id)->count())->toBe(2)
        ->and(Contact::where('external_id', '5511912345678')->value('name'))->toBe('5511912345678');
});

/** What the core's fetch-contacts answers: whatsmeow's store, keyed by JID. */
function fakeFetchContacts(array $data, int $status = 200): void
{
    Http::fake(['core.test/v1/contacts/fetch-contacts*' => Http::response(['success' => true, 'data' => $data], $status)]);
}

/** Owner of the connection's workspace, signed in, no middleware in the way. */
function phoneBookOwner($test, Connection $connection): User
{
    $test->withoutMiddleware();
    $owner = User::findOrFail($connection->tenant->user_id);
    $test->actingAs($owner);

    return $owner;
}

function bookEntry(?string $fullName, string $push = '', ?string $firstName = ''): array
{
    return ['BusinessName' => '', 'FirstName' => $firstName, 'Found' => true, 'FullName' => (string) $fullName, 'PushName' => $push, 'RedactedPhone' => ''];
}

/** Build the preview (the queue is sync here) and read it back. */
function previewPhoneBook($test, Connection $connection): array
{
    $test->postJson("/api/connections/{$connection->id}/phone-contacts/preview")->assertStatus(202);

    return $test->getJson("/api/connections/{$connection->id}/phone-contacts/preview")->assertOk()->json('data');
}

it('shows what an import would do and saves nothing until it is confirmed', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);

    $existing = Contact::createFromExternalData($connection, '555499990001', 'Mari', '555499990001');
    $locked = Contact::createFromExternalData($connection, '5554977776666', 'Zé', '5554977776666');
    $locked->update(['name' => 'José (VIP)', 'name_locked' => true]);
    $same = Contact::createFromExternalData($connection, '5554955554444', 'Ana Souza', '5554955554444');

    fakeFetchContacts([
        '5554999990001@s.whatsapp.net' => bookEntry('Maria Silva'),         // other spelling → rename
        '5554977776666@s.whatsapp.net' => bookEntry('Zé da Padaria'),       // manual → locked
        '5554955554444@s.whatsapp.net' => bookEntry('Ana Souza'),           // same name
        '5511912345678@s.whatsapp.net' => bookEntry('Carlos Novo'),         // new
        '5511933334444@s.whatsapp.net' => bookEntry('Mãe'),                 // new, will be unticked
        '5511900001111@s.whatsapp.net' => bookEntry('', 'Só PushName'),     // not in the book
        '888888888888888@lid' => bookEntry('Ninguém'),                      // unknown lid
        '120363000000000000@g.us' => bookEntry('Grupo'),                    // group
    ]);

    $preview = previewPhoneBook($this, $connection);

    expect($preview['status'])->toBe('ready')
        ->and($preview['counts'])->toMatchArray(['create' => 2, 'rename' => 1, 'same' => 1, 'locked' => 1, 'ignored' => 3])
        ->and(collect($preview['rows'])->pluck('name')->all())->toBe(['Carlos Novo', 'Mãe', 'Maria Silva']);

    $rename = collect($preview['rows'])->firstWhere('action', 'rename');
    expect($rename)->toMatchArray([
        'phone' => '555499990001',
        'name_before' => 'Mari',
        'name' => 'Maria Silva',
        'customer_before' => 'Mari',
        'customer_after' => 'Maria Silva',
    ]);

    // Nothing written by the preview.
    expect($existing->fresh()->name)->toBe('Mari')
        ->and(Contact::where('external_id', '5511912345678')->exists())->toBeFalse()
        ->and($same->fresh()->name_source)->toBeNull();

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", [
        'token' => $preview['token'],
        'skip' => ['5511933334444'],
    ])->assertOk();

    expect($connection->fresh()->credentials['contacts_import'])->toMatchArray(['status' => 'done', 'selected' => 2, 'created' => 1, 'updated' => 1, 'unchanged' => 0])
        ->and($existing->fresh()->name)->toBe('Maria Silva')
        ->and($existing->fresh()->customer->name)->toBe('Maria Silva')
        ->and($locked->fresh()->name)->toBe('José (VIP)')
        ->and(Contact::where('external_id', '5511912345678')->value('name'))->toBe('Carlos Novo')
        ->and(Contact::where('external_id', '5511933334444')->exists())->toBeFalse()
        ->and(Contact::where('external_id', '5511900001111')->exists())->toBeFalse()
        // Same name: now the address book's, so a push name cannot take it.
        ->and($same->fresh()->name_source)->toBe(Contact::NAME_SOURCE_PHONEBOOK);

    // The preview is spent, and a new one has nothing left but the unticked row.
    $this->getJson("/api/connections/{$connection->id}/phone-contacts/preview")->assertJsonPath('data.status', 'none');

    $again = previewPhoneBook($this, $connection);
    expect($again['counts'])->toMatchArray(['create' => 1, 'rename' => 0])
        ->and($again['rows'][0]['name'])->toBe('Mãe');
});

it('lists a person once when the phone holds them under number and lid, or both spellings', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);

    $existing = Contact::createFromExternalData($connection, '5554999990001', 'Mari', '5554999990001');
    $existing->update(['lid' => '123456789012345@lid']);

    fakeFetchContacts([
        '5554999990001@s.whatsapp.net' => bookEntry('Maria Silva'),
        '123456789012345@lid' => bookEntry('Maria Silva'),
        '5511912345678@s.whatsapp.net' => bookEntry('Carlos'),
        '551112345678@s.whatsapp.net' => bookEntry('Carlos'),
    ]);

    $preview = previewPhoneBook($this, $connection);

    expect($preview['counts'])->toMatchArray(['create' => 1, 'rename' => 1])
        ->and($preview['rows'])->toHaveCount(2);
});

it('checks the rules again on confirmation, so a stale preview never wins', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);

    $existing = Contact::createFromExternalData($connection, '5554999990001', 'Mari', '5554999990001');

    fakeFetchContacts([
        '5554999990001@s.whatsapp.net' => bookEntry('Maria Silva'),
        '5511912345678@s.whatsapp.net' => bookEntry('Carlos Novo'),
    ]);

    $preview = previewPhoneBook($this, $connection);

    // In between: someone types a name, and Carlos writes in under the other spelling.
    $existing->update(['name' => 'Maria (vendedora)', 'name_locked' => true]);
    Contact::createFromExternalData($connection, '551112345678', 'Carlos', '551112345678');

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", ['token' => $preview['token']])->assertOk();

    expect($existing->fresh()->name)->toBe('Maria (vendedora)')
        ->and(Contact::where('tenant_id', $connection->tenant_id)->count())->toBe(2)
        ->and(Contact::where('external_id', '551112345678')->value('name'))->toBe('Carlos Novo')
        ->and($connection->fresh()->credentials['contacts_import'])->toMatchArray(['created' => 0, 'updated' => 1, 'unchanged' => 1]);
});

it('refuses an expired preview and an empty selection', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);

    fakeFetchContacts(['5511912345678@s.whatsapp.net' => bookEntry('Carlos Novo')]);

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", ['token' => 'nope'])
        ->assertStatus(410)->assertJsonPath('code', 'contacts_preview_expired');

    $preview = previewPhoneBook($this, $connection);

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", ['token' => 'other-token'])
        ->assertStatus(410);

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", [
        'token' => $preview['token'],
        'skip' => ['5511912345678'],
    ])->assertStatus(422)->assertJsonPath('code', 'nothing_selected');

    expect(Contact::count())->toBe(0);
});

it('reports a preview that could not be read from the phone', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);
    fakeFetchContacts([], 502);

    expect(previewPhoneBook($this, $connection)['status'])->toBe('failed');
});

it('refuses inactive connections and a second import while one runs', function () {
    $connection = phoneBookConnection();
    phoneBookOwner($this, $connection);

    fakeFetchContacts(['5511912345678@s.whatsapp.net' => bookEntry('Carlos Novo')]);
    $preview = previewPhoneBook($this, $connection);

    Queue::fake();
    $this->postJson("/api/connections/{$connection->id}/phone-contacts/import", ['token' => $preview['token']])->assertOk();
    Queue::assertPushed(ImportPhoneContacts::class);
    expect($connection->fresh()->credentials['contacts_import']['status'])->toBe('queued');

    $this->postJson("/api/connections/{$connection->id}/phone-contacts/preview")
        ->assertStatus(409)->assertJsonPath('code', 'contacts_import_running');

    $connection->update(['status' => ConnectionStatus::Inactive]);
    $this->getJson("/api/connections/{$connection->id}/phone-contacts/preview")
        ->assertStatus(422)->assertJsonPath('code', 'connection_inactive');
});
