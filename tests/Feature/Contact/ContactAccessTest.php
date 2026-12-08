<?php

use App\Enums\Broadcast\Status as BroadcastStatus;
use App\Enums\Connection\Channel;
use App\Models\Broadcast;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CrmAutomation;
use App\Models\CrmAutomationRun;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\User;
use App\Services\Contact\ContactConnections;
use App\Services\Mcp\Scopes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\BroadcastFixtures;
use Tests\Support\CrmFixtures;
use Tests\Support\McpFixtures;

/*
 * Who sees which contacts (ContactAccess). Two numbers, one attendant each:
 * Fabio on line A, Giseli on line B. Neither sees every contact; the manager
 * does. A contact is seen by whoever answers one of its connections and by
 * whoever is in charge of the customer.
 */

uses(RefreshDatabase::class);

const ACCESS_PERMISSIONS = [
    ...CrmFixtures::SALES_ADMIN,
    ...CrmFixtures::INSIGHTS,
    'companies.view', 'contacts.update', 'crm-automations.manage',
    'broadcasts.view', 'broadcasts.create', 'broadcasts.send',
];

beforeEach(function () {
    $this->manager = CrmFixtures::user(ACCESS_PERMISSIONS, name: 'Marta');
    $tenant = $this->manager->tenant;

    $this->fabio = CrmFixtures::user(ACCESS_PERMISSIONS, $tenant, 'Fabio', seesAll: false);
    $this->giseli = CrmFixtures::user(ACCESS_PERMISSIONS, $tenant, 'Giseli', seesAll: false);

    $this->lineA = CrmFixtures::connection($this->fabio, name: 'Line A');
    $this->lineB = CrmFixtures::connection($this->giseli, name: 'Line B');

    $this->names = fn (User $user, string $query = '') => collect(
        $this->actingAs($user)->getJson('/api/customers?'.$query)->assertOk()->json('data')
    )->pluck('name')->sort()->values()->all();

    $this->book = fn (User $user, string $query = '') => collect(
        $this->actingAs($user)->getJson('/api/contacts?'.$query)->assertOk()->json('data')
    )->pluck('name')->sort()->values()->all();
});

test('each attendant sees the contacts of their own connection, and the manager sees all', function () {
    CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');

    expect(($this->names)($this->fabio))->toBe(['Ana'])
        ->and(($this->names)($this->giseli))->toBe(['Beto'])
        ->and(($this->names)($this->manager))->toBe(['Ana', 'Beto'])
        ->and(($this->book)($this->fabio))->toBe(['Ana'])
        ->and(($this->book)($this->giseli))->toBe(['Beto'])
        ->and(($this->book)($this->manager))->toBe(['Ana', 'Beto']);
});

test('the owner sees all without the permission', function () {
    $owner = User::factory()->create(['tenant_id' => $this->manager->tenant_id]);
    $role = Role::findOrCreate('owner', 'web');
    $role->givePermissionTo(Permission::findOrCreate('customers.view', 'web'));
    $role->revokePermissionTo('contacts.view-all');
    $owner->assignRole($role);

    CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');

    expect(($this->names)($owner->fresh()))->toBe(['Ana']);
});

test('the person in charge sees a customer who never wrote in', function () {
    Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Importada', 'status' => 'new', 'owner_user_id' => $this->giseli->id]);
    Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Sem ninguém', 'status' => 'new']);

    expect(($this->names)($this->giseli))->toBe(['Importada'])
        ->and(($this->names)($this->fabio))->toBe([])
        // Nobody's and on no connection: for those who see everything.
        ->and(($this->names)($this->manager))->toBe(['Importada', 'Sem ninguém']);
});

test('a customer of one attendant who writes to the other is seen by both, conversations kept apart', function () {
    $contact = CrmFixtures::contact($this->lineB, '5511900000001', 'Ana');
    Customer::whereKey($contact->customer_id)->update(['owner_user_id' => $this->giseli->id]);
    $onB = CrmFixtures::conversation($contact, $this->lineB);

    $this->actingAs($this->fabio)->getJson("/api/customers/{$contact->customer_id}")->assertNotFound();

    $onA = CrmFixtures::conversation($contact, $this->lineA);

    foreach ([[$this->fabio, $onA, 'Line A'], [$this->giseli, $onB, 'Line B']] as [$user, $own, $line]) {
        $this->actingAs($user)->getJson("/api/customers/{$contact->customer_id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.connections')
            ->assertJsonPath('data.connections.0.name', $line);
        $this->actingAs($user)->getJson("/api/customers/{$contact->customer_id}/conversations")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    $this->actingAs($this->manager)->getJson("/api/customers/{$contact->customer_id}")
        ->assertOk()->assertJsonCount(2, 'data.connections');
});

test('several attendants on one connection share its contacts', function () {
    $second = CrmFixtures::user(ACCESS_PERMISSIONS, $this->manager->tenant, 'Cati', seesAll: false);
    $second->connections()->attach($this->lineA->id);
    CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');

    expect(($this->names)($second))->toBe(['Ana']);
});

test('losing a connection takes its contacts away', function () {
    CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    $this->fabio->connections()->detach($this->lineA->id);

    expect(($this->names)($this->fabio->fresh()))->toBe([]);
});

test('every identity of a visible customer is visible in the contact book too', function () {
    $whatsapp = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    $instagramLine = CrmFixtures::connection($this->giseli, Channel::Instagram, 'IG');
    $instagram = CrmFixtures::contact($instagramLine, 'IGSID-1', 'ana.ig');
    $instagram->update(['customer_id' => $whatsapp->customer_id]);

    expect(($this->book)($this->fabio))->toBe(['Ana', 'ana.ig']);
});

test('a conversation links its contact even when model events do not run', function () {
    $contact = CrmFixtures::contact($this->lineB, '5511900000001', 'Ana');
    Event::fake();

    $conversation = new Conversation(['contact_id' => $contact->id, 'connection_id' => $this->lineA->id, 'external_id' => 'x', 'status' => 'pending']);
    $conversation->saveQuietly();

    expect($contact->connections()->pluck('connections.id')->all())->toEqualCanonicalizing([$this->lineA->id, $this->lineB->id]);
});

test('a contact outside their reach cannot be read, changed or written to', function () {
    $contact = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');
    $mine = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    $as = fn () => $this->actingAs($this->fabio);

    $as()->getJson("/api/customers/{$contact->customer_id}")->assertNotFound();
    $as()->putJson("/api/customers/{$contact->customer_id}", ['name' => 'X'])->assertNotFound();
    $as()->putJson("/api/contacts/{$contact->id}", ['name' => 'X'])->assertNotFound();
    $as()->postJson("/api/contacts/{$contact->id}/tags", ['tags' => []])->assertNotFound();
    $as()->getJson("/api/contacts/{$contact->id}/customer")->assertForbidden();
    $as()->postJson("/api/customers/{$mine->customer_id}/contacts", ['contact_id' => $contact->id])->assertNotFound();
    $as()->postJson("/api/customers/{$mine->customer_id}/merge", ['source_id' => $contact->customer_id])->assertNotFound();
    $as()->postJson('/api/conversations', ['contact_id' => $contact->id, 'connection_id' => $this->lineA->id, 'message' => 'Oi'])->assertNotFound();
    $as()->postJson('/api/customers/bulk', ['action' => 'set_status', 'value' => 'inactive', 'ids' => [$contact->customer_id]])->assertOk();

    expect($contact->fresh()->name)->toBe('Beto')
        ->and(Customer::find($contact->customer_id)->status->value)->toBe('new');
});

test('a contact can only be added to a connection they have', function () {
    $this->actingAs($this->fabio)
        ->postJson('/api/contacts', ['name' => 'X', 'phone_number' => '5511900000009', 'connection_id' => $this->lineB->id])
        ->assertForbidden()
        ->assertJsonPath('code', 'connection_forbidden');
});

test('adding a number that another connection already has makes it theirs too, without renaming it', function () {
    $api = CrmFixtures::connection($this->fabio, Channel::WhatsappApiway, 'API Way');
    $api->update(['credentials' => ['instance_id' => 'i', 'token' => 't']]);
    $other = CrmFixtures::connection($this->giseli, Channel::WhatsappApiway, 'API Way B');
    $contact = CrmFixtures::contact($other, '5511900000009', 'Cliente da Giseli');

    Http::fake(['*/v1/contacts/phone-exists*' => Http::response(['exists' => true, 'phoneNumber' => '5511900000009'], 200)]);

    $response = $this->actingAs($this->fabio)
        ->postJson('/api/contacts', ['name' => 'Outro nome', 'phone_number' => '5511900000009', 'connection_id' => $api->id]);

    expect($response->status())->toBeIn([200, 201])
        ->and($response->json('data.id'))->toBe($contact->id)
        ->and($contact->fresh()->name)->toBe('Cliente da Giseli')
        ->and($contact->connections()->whereKey($api->id)->exists())->toBeTrue();
});

test('the connection filter and column never go past the connections they may open', function () {
    $both = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    CrmFixtures::conversation($both, $this->lineB);
    CrmFixtures::contact($this->lineA, '5511900000003', 'Caio');
    CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');

    expect(($this->names)($this->manager, "connection[]={$this->lineB->id}"))->toBe(['Ana', 'Beto'])
        ->and(($this->names)($this->fabio, "connection[]={$this->lineA->id}"))->toBe(['Ana', 'Caio'])
        ->and(($this->names)($this->fabio, "connection[]={$this->lineB->id}"))->toBe([])
        ->and(($this->book)($this->manager, "connection[]={$this->lineB->id}"))->toBe(['Ana', 'Beto'])
        ->and(($this->book)($this->fabio, "connection[]={$this->lineB->id}"))->toBe([]);

    $row = collect($this->actingAs($this->fabio)->getJson('/api/contacts')->json('data'))->firstWhere('id', $both->id);
    expect(collect($row['connections'])->pluck('name')->all())->toBe(['Line A']);

    $row = collect($this->actingAs($this->manager)->getJson('/api/contacts')->json('data'))->firstWhere('id', $both->id);
    expect(collect($row['connections'])->pluck('name')->all())->toBe(['Line A', 'Line B']);
});

test('leads, deals and tasks follow the customer, and whoever they were handed to keeps them', function () {
    $contact = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');
    $customer = $contact->customer_id;
    $as = fn (User $user) => $this->actingAs($user);

    $lead = $as($this->manager)->postJson('/api/leads', ['title' => 'Lead B', 'customer_id' => $customer, 'owner_user_id' => null])->assertCreated()->json('data.id');
    $deal = $as($this->manager)->postJson('/api/deals', ['title' => 'Deal B', 'customer_id' => $customer, 'owner_user_id' => null])->assertCreated()->json('data.id');
    $task = $as($this->manager)->postJson('/api/crm/tasks', ['title' => 'Task B', 'subject_type' => 'customer', 'subject_id' => $customer, 'assignee_user_id' => $this->manager->id])->assertCreated()->json('data.id');
    $as($this->manager)->postJson('/api/crm/activities', ['type' => 'call', 'body' => 'Segredo', 'subject_type' => 'customer', 'subject_id' => $customer])->assertCreated();

    $as($this->giseli)->getJson("/api/leads/{$lead}")->assertOk();
    $as($this->giseli)->getJson("/api/deals/{$deal}")->assertOk();
    $as($this->giseli)->getJson('/api/crm/tasks?assignee=all')->assertJsonCount(1, 'data');
    $as($this->giseli)->getJson('/api/crm/activities')->assertJsonCount(1, 'data');

    $as($this->fabio)->getJson('/api/leads')->assertJsonCount(0, 'data');
    $as($this->fabio)->getJson("/api/leads/{$lead}")->assertNotFound();
    $as($this->fabio)->getJson("/api/deals/{$deal}")->assertNotFound();
    $as($this->fabio)->getJson('/api/crm/tasks?assignee=all')->assertJsonCount(0, 'data');
    $as($this->fabio)->postJson("/api/crm/tasks/{$task}/complete")->assertNotFound();
    $as($this->fabio)->getJson('/api/crm/activities')->assertJsonCount(0, 'data');
    $as($this->fabio)->postJson('/api/deals', ['title' => 'X', 'customer_id' => $customer])->assertUnprocessable();

    Lead::whereKey($lead)->update(['owner_user_id' => $this->fabio->id]);
    Deal::whereKey($deal)->update(['owner_user_id' => $this->fabio->id]);
    $as($this->manager)->postJson('/api/crm/tasks', ['title' => 'On the deal', 'subject_type' => 'deal', 'subject_id' => $deal, 'assignee_user_id' => $this->manager->id])->assertCreated();

    $as($this->fabio)->getJson("/api/leads/{$lead}")->assertOk();
    $as($this->fabio)->getJson("/api/deals/{$deal}")->assertOk();
    $as($this->fabio)->getJson('/api/crm/tasks?assignee=all')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'On the deal');
    // Being handed the lead is not being handed the customer…
    $as($this->fabio)->getJson("/api/customers/{$customer}")->assertNotFound();
    // …but the lead can still be worked to the end.
    $as($this->fabio)->postJson("/api/leads/{$lead}/convert")->assertCreated()->assertJsonPath('data.customer.id', $customer);
});

test('a task about nobody in particular stays everyone\'s', function () {
    $this->actingAs($this->manager)->postJson('/api/crm/tasks', ['title' => 'Estoque', 'assignee_user_id' => $this->manager->id])->assertCreated();

    $this->actingAs($this->fabio)->getJson('/api/crm/tasks?assignee=all')->assertJsonCount(1, 'data');
});

test('a related customer they cannot see is left out by name', function () {
    $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana')->customer_id;
    $beto = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto')->customer_id;
    $this->actingAs($this->manager)->postJson("/api/customers/{$ana}/relationships", ['related_customer_id' => $beto, 'label' => 'Sócio'])->assertCreated();

    $this->actingAs($this->manager)->getJson("/api/customers/{$ana}")->assertJsonCount(1, 'relationships');
    $this->actingAs($this->fabio)->getJson("/api/customers/{$ana}")->assertOk()->assertJsonCount(0, 'relationships');

    foreach (["/api/customers/{$ana}/timeline", '/api/crm/activities?include_system=1'] as $url) {
        $seen = $this->actingAs($this->fabio)->getJson($url)->assertOk();
        expect($seen->getContent())->toContain('relationship_added')->not->toContain('Beto');
        expect($this->actingAs($this->manager)->getJson($url)->getContent())->toContain('Beto');
    }

    $this->actingAs($this->fabio)->deleteJson("/api/customers/{$ana}/relationships/{$beto}")->assertNotFound();
});

test('exports, segments and automation history stop at what they may see', function () {
    $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana Alves')->customer_id;
    $beto = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto Brito')->customer_id;

    $export = $this->actingAs($this->fabio)->get('/api/crm/export/customers')->assertOk()->streamedContent();
    expect($export)->toContain('Ana Alves')->not->toContain('Beto Brito');

    $this->actingAs($this->fabio)->postJson('/api/crm/segments/preview', ['match' => 'all', 'rules' => []])
        ->assertOk()->assertJsonPath('count', 1);

    $automation = CrmAutomation::query()->forceCreate([
        'tenant_id' => $this->manager->tenant_id, 'name' => 'A', 'trigger' => 'deal_created',
        'conditions' => json_encode([]), 'actions' => json_encode([]), 'is_active' => false,
    ]);

    foreach ([[$ana, 'Ana Alves'], [$beto, 'Beto Brito']] as [$id, $name]) {
        CrmAutomationRun::query()->forceCreate([
            'tenant_id' => $this->manager->tenant_id, 'automation_id' => $automation->id, 'trigger' => 'deal_created',
            'subject_type' => 'customer', 'subject_id' => $id, 'subject_title' => $name, 'customer_id' => $id, 'status' => 'succeeded',
        ]);
    }

    $this->actingAs($this->fabio)->getJson('/api/crm/automations/runs')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject.title', 'Ana Alves');
    $this->actingAs($this->manager)->getJson('/api/crm/automations/runs')->assertJsonCount(2, 'data');
});

test('what an attendant creates without naming anybody is theirs, and only for them', function () {
    $this->actingAs($this->fabio)->postJson('/api/customers', ['name' => 'Nova'])->assertCreated()->assertJsonPath('data.owner.id', $this->fabio->id);
    $this->actingAs($this->fabio)->postJson('/api/customers', ['name' => 'Da Giseli', 'owner_user_id' => $this->giseli->id])->assertCreated()->assertJsonPath('data.owner.id', $this->giseli->id);
    $this->actingAs($this->manager)->postJson('/api/customers', ['name' => 'Da gestão'])->assertCreated()->assertJsonPath('data.owner', null);

    expect(($this->names)($this->fabio))->toBe(['Nova']);
});

test('an import neither changes nor names somebody else\'s customer', function () {
    Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Segredo Ltda', 'phone' => '5511900000002', 'status' => 'new', 'owner_user_id' => $this->giseli->id]);

    $csv = "nome,telefone,email\nTentativa,5511900000002,novo@example.com\nCliente novo,5511900000007,\n";
    $preview = $this->actingAs($this->fabio)->post('/api/customers/import/preview', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])->assertOk()->json();
    $preview = $preview['data'] ?? $preview;

    foreach (['fill', 'overwrite', 'skip'] as $index => $onMatch) {
        if ($index > 0) {
            $preview = $this->actingAs($this->fabio)->post('/api/customers/import/preview', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])->json();
            $preview = $preview['data'] ?? $preview;
        }

        $report = $this->actingAs($this->fabio)->postJson('/api/customers/import', [
            'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => $onMatch,
        ])->assertOk();

        expect($report->getContent())->not->toContain('Segredo')
            ->and(($report->json('data') ?? $report->json())['skipped'])->toBe(1);
    }

    $theirs = Customer::firstWhere('phone', '5511900000002');
    expect($theirs->name)->toBe('Segredo Ltda')
        ->and($theirs->email)->toBeNull()
        ->and($theirs->owner_user_id)->toBe($this->giseli->id)
        ->and(Customer::firstWhere('phone', '5511900000007')->owner_user_id)->toBe($this->fabio->id);
});

describe('importing into a connection', function () {
    beforeEach(function () {
        $this->import = function (User $user, string $csv, ?int $connectionId, string $onMatch = 'fill') {
            $preview = $this->actingAs($user)
                ->post('/api/customers/import/preview', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])
                ->assertOk()->json();

            return $this->actingAs($user)->postJson('/api/customers/import', [
                'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => $onMatch, 'connection_id' => $connectionId,
            ]);
        };
        $this->given = fn (Customer $customer) => $customer->connections()->pluck('connections.id')->all();
    });

    test('everyone on it sees the customers from the start, and nobody else does', function () {
        $second = CrmFixtures::user(ACCESS_PERMISSIONS, $this->manager->tenant, 'Cati', seesAll: false);
        $second->connections()->attach($this->lineA->id);
        $this->manager->connections()->attach($this->lineA->id);

        ($this->import)($this->manager, "nome,telefone\nAna,5511900000001\n", $this->lineA->id)
            ->assertOk()->assertJsonPath('created', 1);

        expect(($this->names)($this->fabio))->toBe(['Ana'])
            ->and(($this->names)($second))->toBe(['Ana'])
            ->and(($this->names)($this->giseli))->toBe([])
            ->and(($this->names)($this->fabio, "connection[]={$this->lineA->id}"))->toBe(['Ana'])
            ->and(($this->names)($this->manager, "connection[]={$this->lineB->id}"))->toBe([]);

        $customer = Customer::firstWhere('name', 'Ana');
        expect($customer->owner_user_id)->toBeNull();

        $this->actingAs($this->fabio)->getJson('/api/customers')->assertJsonPath('data.0.connections.0.name', 'Line A');
        $this->actingAs($this->fabio)->getJson("/api/customers/{$customer->id}")->assertOk()->assertJsonPath('data.connections.0.name', 'Line A');
        $this->assertDatabaseHas('audit_logs', ['action' => 'crm.import']);
    });

    test('the person in charge in the file still counts, alongside the connection', function () {
        ($this->import)($this->fabio, "nome,telefone,responsavel\nAna,5511900000001,Giseli\nBeto,5511900000002,\n", $this->lineA->id)->assertOk();

        expect(($this->names)($this->fabio))->toBe(['Ana', 'Beto'])
            ->and(($this->names)($this->giseli))->toBe(['Ana'])
            ->and(Customer::firstWhere('name', 'Beto')->owner_user_id)->toBe($this->fabio->id);

        $row = $this->actingAs($this->giseli)->getJson('/api/customers')->json('data.0');
        expect($row['connections'])->toBe([]);
    });

    test('writing in on another connection adds to it, shown once each', function () {
        ($this->import)($this->fabio, "nome,telefone\nAna,5511900000001\n", $this->lineA->id)->assertOk();
        $contact = CrmFixtures::contact($this->lineB, '5511900000001', 'Ana');
        CrmFixtures::conversation($contact, $this->lineA);

        expect(Customer::count())->toBe(1)
            ->and(($this->names)($this->fabio))->toBe(['Ana'])
            ->and(($this->names)($this->giseli))->toBe(['Ana']);

        $shown = $this->actingAs($this->manager)->getJson('/api/customers')->json('data.0.connections');
        expect(collect($shown)->pluck('name')->all())->toBe(['Line A', 'Line B']);
    });

    test('only a connection the importer has, refused before the file is used up', function () {
        $stranger = CrmFixtures::user(ACCESS_PERMISSIONS, name: 'Other workspace');
        $foreign = CrmFixtures::connection($stranger, name: 'Foreign');
        $csv = "nome,telefone\nAna,5511900000001\n";
        $preview = $this->actingAs($this->fabio)->post('/api/customers/import/preview', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)])->json();
        $commit = fn (?int $connection) => $this->actingAs($this->fabio)->postJson('/api/customers/import', [
            'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill', 'connection_id' => $connection,
        ]);

        $commit($this->lineB->id)->assertUnprocessable()->assertJsonValidationErrorFor('connection_id');
        $commit($foreign->id)->assertUnprocessable();
        expect(Customer::where('tenant_id', $this->manager->tenant_id)->count())->toBe(0);

        $commit($this->lineA->id)->assertOk()->assertJsonPath('created', 1);
    });

    test('filling in only places a customer who is on no connection', function () {
        $loose = Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Solta', 'phone' => '5511900000001', 'status' => 'new']);
        $writes = Customer::find(CrmFixtures::contact($this->lineB, '5511900000002', 'Beto')->customer_id);
        $given = Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Dada', 'phone' => '5511900000003', 'status' => 'new']);
        $given->connections()->attach($this->lineB->id);
        $this->manager->connections()->attach($this->lineA->id);
        $csv = "nome,telefone\nSolta,5511900000001\nBeto,5511900000002\nDada,5511900000003\n";

        ($this->import)($this->manager, $csv, $this->lineA->id, 'skip')->assertOk()->assertJsonPath('unchanged', 3);
        expect(($this->given)($loose))->toBe([]);

        ($this->import)($this->manager, $csv, $this->lineA->id)->assertOk()
            ->assertJsonPath('updated', 1)->assertJsonPath('unchanged', 2);

        expect(($this->given)($loose))->toBe([$this->lineA->id])
            ->and(($this->given)($writes))->toBe([])
            ->and(($this->given)($given))->toBe([$this->lineB->id])
            ->and(($this->names)($this->fabio))->toBe(['Solta']);
    });

    test('replacing moves a customer, but never off a connection the importer cannot open', function () {
        $customer = Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Ana', 'phone' => '5511900000001', 'status' => 'new', 'owner_user_id' => $this->fabio->id]);
        $customer->connections()->attach($this->lineB->id);
        $csv = "nome,telefone\nAna,5511900000001\n";

        ($this->import)($this->fabio, $csv, $this->lineA->id, 'overwrite')->assertOk();
        expect(($this->given)($customer))->toEqualCanonicalizing([$this->lineA->id, $this->lineB->id]);

        // Both lines are the manager's to move between; the file picked wrong is put right.
        $this->manager->connections()->attach([$this->lineA->id, $this->lineB->id]);
        ($this->import)($this->manager->fresh(), $csv, $this->lineB->id, 'overwrite')->assertOk();
        expect(($this->given)($customer))->toBe([$this->lineB->id]);
    });

    test('no connection leaves the ones they have alone', function () {
        $customer = Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => 'Ana', 'phone' => '5511900000001', 'status' => 'new']);
        $customer->connections()->attach($this->lineB->id);

        ($this->import)($this->manager, "nome,telefone\nAna,5511900000001\n", null, 'overwrite')->assertOk();

        expect(($this->given)($customer))->toBe([$this->lineB->id]);
    });

    test('merging two customers keeps the connections of both', function () {
        [$a, $b] = collect(['A', 'B'])->map(fn ($name) => Customer::create(['tenant_id' => $this->manager->tenant_id, 'name' => $name, 'status' => 'new']))->all();
        $a->connections()->attach($this->lineA->id);
        $b->connections()->attach([$this->lineA->id, $this->lineB->id]);

        $this->actingAs($this->manager)->postJson("/api/customers/{$a->id}/merge", ['source_id' => $b->id])->assertOk();

        expect(($this->given)($a))->toEqualCanonicalizing([$this->lineA->id, $this->lineB->id]);
    });
});

describe('one number shared by several attendants', function () {
    beforeEach(function () {
        // Line A is shared by Fabio and Giseli, each seeing their own customers.
        $this->giseli->connections()->attach($this->lineA->id);
        $this->lineA->update(['contact_visibility' => 'handler']);
        $this->fabio = $this->fabio->fresh();
        $this->giseli = $this->giseli->fresh();
    });

    test('each sees the customers whose conversation they handle; nobody sees the queue\'s', function () {
        $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
        $beto = CrmFixtures::contact($this->lineA, '5511900000002', 'Beto');
        $caio = CrmFixtures::contact($this->lineA, '5511900000003', 'Caio');
        CrmFixtures::conversation($ana, $this->lineA, ['status' => 'active', 'user_id' => $this->fabio->id]);
        CrmFixtures::conversation($beto, $this->lineA, ['status' => 'active', 'user_id' => $this->giseli->id]);
        CrmFixtures::conversation($caio, $this->lineA);

        expect(($this->names)($this->fabio))->toBe(['Ana'])
            ->and(($this->names)($this->giseli))->toBe(['Beto'])
            ->and(($this->names)($this->manager))->toBe(['Ana', 'Beto', 'Caio'])
            ->and(($this->book)($this->fabio))->toBe(['Ana'])
            ->and(($this->book)($this->giseli))->toBe(['Beto']);
    });

    test('the inbox does not change: both still see every conversation of the number', function () {
        $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
        $mine = CrmFixtures::conversation($ana, $this->lineA, ['status' => 'active', 'user_id' => $this->fabio->id]);
        $queued = CrmFixtures::conversation(CrmFixtures::contact($this->lineA, '5511900000003', 'Caio'), $this->lineA);

        foreach ([$this->fabio, $this->giseli] as $user) {
            expect(Conversation::query()->visibleTo($user)->pluck('id')->all())->toEqualCanonicalizing([$mine->id, $queued->id]);
        }
    });

    test('a transfer hands the customer over, unless the first attendant still looks after them', function () {
        $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
        $thread = CrmFixtures::conversation($ana, $this->lineA, ['status' => 'active', 'user_id' => $this->fabio->id]);

        $thread->update(['user_id' => $this->giseli->id]);
        expect(($this->names)($this->fabio))->toBe([])
            ->and(($this->names)($this->giseli))->toBe(['Ana']);

        // Another conversation of theirs Fabio handled, or being in charge of them, keeps them his too.
        CrmFixtures::conversation($ana, $this->lineA, ['status' => 'resolved', 'user_id' => $this->fabio->id]);
        expect(($this->names)($this->fabio))->toBe(['Ana']);

        Conversation::query()->where('user_id', $this->fabio->id)->update(['user_id' => $this->giseli->id]);
        Customer::whereKey($ana->customer_id)->update(['owner_user_id' => $this->fabio->id]);
        expect(($this->names)($this->fabio))->toBe(['Ana'])
            ->and(($this->names)($this->giseli))->toBe(['Ana']);
    });

    test('the team\'s other numbers keep showing everything', function () {
        $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
        CrmFixtures::conversation($ana, $this->lineB);

        // Giseli is on line B, whose contacts the whole team sees.
        expect(($this->names)($this->giseli))->toBe(['Ana'])
            ->and(($this->names)($this->fabio))->toBe([]);
    });

    test('importing into the number does not hand the customers to everyone on it', function () {
        $preview = $this->actingAs($this->manager)
            ->post('/api/customers/import/preview', ['file' => UploadedFile::fake()->createWithContent('c.csv', "nome,telefone,responsavel\nAna,5511900000001,Fabio\nBeto,5511900000002,\n")])
            ->json();
        $this->manager->connections()->attach($this->lineA->id);
        $this->actingAs($this->manager->fresh())->postJson('/api/customers/import', [
            'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill', 'connection_id' => $this->lineA->id,
        ])->assertOk()->assertJsonPath('created', 2);

        expect(($this->names)($this->fabio))->toBe(['Ana'])
            ->and(($this->names)($this->giseli))->toBe([])
            ->and(($this->names)($this->manager))->toBe(['Ana', 'Beto']);
    });

    test('a contact added by hand belongs to whoever added it', function () {
        $api = CrmFixtures::connection($this->fabio, Channel::WhatsappApiway, 'API Way');
        $api->update(['credentials' => ['instance_id' => 'i', 'token' => 't'], 'contact_visibility' => 'handler']);
        $this->giseli->connections()->attach($api->id);
        Http::fake(['*/v1/contacts/phone-exists*' => Http::response(['exists' => true, 'phoneNumber' => '5511900000009'], 200)]);

        $this->actingAs($this->fabio->fresh())
            ->postJson('/api/contacts', ['name' => 'Novo', 'phone_number' => '5511900000009', 'connection_id' => $api->id])
            ->assertSuccessful();

        expect(($this->names)($this->fabio->fresh()))->toBe(['Novo'])
            ->and(($this->names)($this->giseli->fresh()))->toBe([]);
    });

    test('a group on the number stays visible to everyone on it', function () {
        $group = Contact::create(['tenant_id' => $this->manager->tenant_id, 'external_id' => '120363@g.us', 'channel' => 'whatsapp_official', 'name' => 'Grupo', 'is_group' => true, 'group_removed_at' => now()]);
        ContactConnections::link($group, $this->lineA);

        foreach ([$this->fabio, $this->giseli] as $user) {
            $this->actingAs($user)->getJson('/api/groups/removed')->assertOk()->assertJsonCount(1, 'data');
        }
    });

    test('a colleague\'s campaign on the number is not shown, but the manager sees it', function () {
        Queue::fake();
        $ana = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
        CrmFixtures::conversation($ana, $this->lineA, ['status' => 'active', 'user_id' => $this->fabio->id]);

        $id = $this->actingAs($this->fabio)
            ->postJson('/api/broadcasts', BroadcastFixtures::templateCampaign($this->lineA, ['contact_ids' => [$ana->id]]))
            ->assertCreated()->json('data.id');

        $this->actingAs($this->giseli)->getJson('/api/broadcasts')->assertJsonCount(0, 'data');
        $this->actingAs($this->giseli)->getJson("/api/broadcasts/{$id}/recipients")->assertNotFound();
        $this->actingAs($this->manager)->getJson("/api/broadcasts/{$id}")->assertOk();
    });

    test('the setting is the connection\'s, kept on a copy and refused for e-mail', function () {
        $owner = User::factory()->create(['tenant_id' => $this->manager->tenant_id]);
        $owner->assignRole(Role::findOrCreate('owner', 'web'));
        $owner->givePermissionTo([Permission::findOrCreate('connections.update', 'web'), Permission::findOrCreate('connections.create', 'web')]);
        $as = fn () => $this->actingAs($owner->fresh());

        $as()->putJson("/api/connections/{$this->lineB->id}", ['name' => 'Line B', 'contact_visibility' => 'handler'])
            ->assertOk()->assertJsonPath('data.contact_visibility', 'handler');
        $as()->putJson("/api/connections/{$this->lineB->id}", ['name' => 'Line B', 'contact_visibility' => 'everyone'])
            ->assertUnprocessable();
        // Leaving the field out keeps it.
        $as()->putJson("/api/connections/{$this->lineB->id}", ['name' => 'Line B renamed'])
            ->assertOk()->assertJsonPath('data.contact_visibility', 'handler');

        $email = CrmFixtures::connection($owner, Channel::Email, 'Mail');
        $as()->putJson("/api/connections/{$email->id}", ['name' => 'Mail', 'contact_visibility' => 'handler'])
            ->assertUnprocessable();

        $as()->postJson("/api/connections/{$this->lineB->id}/duplicate")
            ->assertCreated()->assertJsonPath('data.contact_visibility', 'handler');
    });
});

test('a campaign goes out only from a connection they have, to contacts they see', function () {
    Queue::fake();
    $mine = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    $theirs = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');

    $this->actingAs($this->fabio)
        ->postJson('/api/broadcasts', BroadcastFixtures::templateCampaign($this->lineB, ['contact_ids' => [$mine->id]]))
        ->assertForbidden()->assertJsonPath('code', 'connection_forbidden');

    $id = $this->actingAs($this->fabio)
        ->postJson('/api/broadcasts', BroadcastFixtures::templateCampaign($this->lineA, ['contact_ids' => [$mine->id, $theirs->id]]))
        ->assertCreated()->json('data.id');

    expect(Broadcast::find($id)->recipients()->pluck('contact_id')->all())->toBe([$mine->id]);

    // Giseli neither sees nor drives Fabio's.
    $this->actingAs($this->giseli)->getJson('/api/broadcasts')->assertJsonCount(0, 'data');
    $this->actingAs($this->giseli)->getJson("/api/broadcasts/{$id}/recipients")->assertNotFound();
    $this->actingAs($this->giseli)->postJson("/api/broadcasts/{$id}/start")->assertNotFound();

    // The manager sees it, and may stop it, but has no access to the number.
    $this->actingAs($this->manager)->getJson("/api/broadcasts/{$id}")->assertOk();
    $this->actingAs($this->manager)->postJson("/api/broadcasts/{$id}/start")->assertForbidden();
    $this->actingAs($this->manager)->postJson("/api/broadcasts/{$id}/cancel")->assertOk();
});

test('editing a campaign keeps the recipients its author picked', function () {
    $this->manager->connections()->attach($this->lineA->id);
    $mine = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    $theirs = CrmFixtures::contact($this->lineB, '5511900000002', 'Beto');
    $never = CrmFixtures::contact($this->lineB, '5511900000003', 'Caio');

    $id = $this->actingAs($this->manager)
        ->postJson('/api/broadcasts', BroadcastFixtures::templateCampaign($this->lineA, ['contact_ids' => [$mine->id, $theirs->id]]))
        ->assertCreated()->json('data.id');

    $this->actingAs($this->fabio)
        ->putJson("/api/broadcasts/{$id}", BroadcastFixtures::templateCampaign($this->lineA, ['contact_ids' => [$mine->id, $theirs->id, $never->id]]))
        ->assertOk();

    expect(Broadcast::find($id)->recipients()->pluck('contact_id')->all())->toEqualCanonicalizing([$mine->id, $theirs->id]);
});

test('a template goes out only from a number they have', function () {
    Http::fake();
    $payload = ['phone_number' => '5511900000001', 'template_name' => 'oi', 'language' => 'pt_BR'];
    Permission::findOrCreate('templates.send', 'web');
    $this->fabio->givePermissionTo('templates.send');

    $this->actingAs($this->fabio)->postJson('/api/templates/send', $payload + ['connection_id' => $this->lineB->id])->assertNotFound();

    Http::assertNothingSent();
    expect(Contact::count())->toBe(0);
});

test('an assistant connected over MCP follows the same campaign rules', function () {
    Queue::fake();
    config(['mcp.enabled' => true]);
    $user = McpFixtures::user(['broadcasts.view', 'broadcasts.send'], ['mcp' => true, 'campaigns' => true]);
    $line = CrmFixtures::connection($user, name: 'Mine');
    $user->connections()->detach($line->id);
    $author = CrmFixtures::user([], $user->tenant, 'Author');

    $campaign = Broadcast::create([
        'tenant_id' => $user->tenant_id, 'connection_id' => $line->id, 'created_by' => $author->id, 'name' => 'Secreta',
        'status' => BroadcastStatus::Paused, 'content_type' => 'template', 'payload' => ['template_name' => 'x'], 'rate_per_minute' => 10,
    ]);
    [, $token] = McpFixtures::connect($user, [Scopes::CAMPAIGNS_READ, Scopes::CAMPAIGNS_WRITE]);

    expect(McpFixtures::tool($this, $token, 'list_campaigns')['structuredContent']['campaigns'])->toBe([])
        ->and(McpFixtures::tool($this, $token, 'get_campaign', ['campaign_id' => $campaign->id])['isError'])->toBeTrue();

    $user->givePermissionTo('contacts.view-all');

    expect(json_encode(McpFixtures::tool($this, $token, 'list_campaigns')))->toContain('Secreta')
        ->and(json_encode(McpFixtures::tool($this, $token, 'resume_campaign', ['campaign_id' => $campaign->id])))->toContain('no access to the connection')
        ->and($campaign->fresh()->status)->toBe(BroadcastStatus::Paused);
});

test('the permission is handed to everyone who already had access when it ships', function () {
    $tenantId = $this->manager->tenant_id;
    $role = Role::query()->create(['name' => 'Vendas', 'guard_name' => 'web', 'tenant_id' => $tenantId]);
    $platform = Role::query()->create(['name' => 'platform-x', 'guard_name' => 'web', 'is_platform' => true]);
    $bare = User::factory()->create(['tenant_id' => $tenantId]);

    (require database_path('migrations/2026_11_30_000200_add_contacts_view_all_permission.php'))->up();

    expect($role->fresh()->hasPermissionTo('contacts.view-all'))->toBeTrue()
        ->and($platform->fresh()->hasPermissionTo('contacts.view-all'))->toBeFalse()
        ->and($bare->fresh()->checkPermissionTo('contacts.view-all'))->toBeTrue();
});

test('existing conversations are linked, and a phone book can be handed to its connection', function () {
    $written = CrmFixtures::contact($this->lineA, '5511900000001', 'Ana');
    CrmFixtures::conversation($written, $this->lineB);
    $synced = CrmFixtures::contact($this->lineB, '5511900000002', 'Da agenda');
    $older = CrmFixtures::contact($this->lineB, '5511900000003', 'Antigo');
    $instagram = CrmFixtures::contact(CrmFixtures::connection($this->giseli, Channel::Instagram, 'IG'), 'IGSID-1', 'ig');
    DB::table('contact_connections')->delete();
    Contact::whereKey([$synced->id, $instagram->id])->update(['created_at' => '2026-11-27 19:54:30']);
    Contact::whereKey($older->id)->update(['created_at' => '2026-11-20 10:00:00']);

    expect(ContactConnections::backfill(dryRun: true))->toBe(1)
        ->and(DB::table('contact_connections')->count())->toBe(0);

    $this->artisan('contacts:link-connections')->assertSuccessful();
    $this->artisan('contacts:link-connections')->assertSuccessful();
    expect($written->connections()->pluck('connections.id')->all())->toBe([$this->lineB->id]);

    $window = ['--connection' => $this->lineB->id, '--from' => '2026-11-27 19:54:00', '--to' => '2026-11-27 19:55:00'];
    $this->artisan('contacts:link-connections', $window + ['--dry-run' => true])->assertSuccessful();
    expect($synced->connections()->count())->toBe(0);

    $this->artisan('contacts:link-connections', $window)->assertSuccessful();
    expect($synced->connections()->pluck('connections.id')->all())->toBe([$this->lineB->id])
        ->and($older->connections()->count())->toBe(0)
        // Another channel's contact in the same minute is not this phone's.
        ->and($instagram->connections()->count())->toBe(0);

    $this->artisan('contacts:link-connections', ['--connection' => $this->lineB->id])->assertFailed();
});

test('adding an API Way contact reads the core\'s wrapped answer and its JID', function () {
    $owner = CrmFixtures::user([]);
    $api = CrmFixtures::connection($owner, Channel::WhatsappApiway, 'API Way');
    $api->update(['credentials' => ['instance_id' => 'i', 'token' => 't']]);

    // What the core actually answers (probed on production, Dec 2026): the
    // result sits under `data`, and the number comes back as a JID.
    Http::fake(['*/v1/contacts/phone-exists*' => Http::sequence()
        ->push(['success' => true, 'data' => ['exists' => true, 'jid' => '555499938642@s.whatsapp.net']], 200)
        ->push(['success' => true, 'data' => ['exists' => true, 'jid' => '120363999@lid']], 200)
        ->push(['success' => true, 'data' => ['exists' => false, 'jid' => '5511900000000@s.whatsapp.net']], 200)]);

    // The ninth digit WhatsApp dropped is the number stored.
    $this->actingAs($owner)
        ->postJson('/api/contacts', ['name' => 'Loja', 'phone_number' => '5554999386422', 'connection_id' => $api->id])
        ->assertSuccessful();
    expect(App\Models\Contact::where('name', 'Loja')->value('external_id'))->toBe('555499938642');

    // An @lid alias keeps the number typed and stores the alias beside it.
    $this->actingAs($owner)
        ->postJson('/api/contacts', ['name' => 'Pet', 'phone_number' => '+55 54 99111-2222', 'connection_id' => $api->id])
        ->assertSuccessful();
    $pet = App\Models\Contact::where('name', 'Pet')->first();
    expect($pet->external_id)->toBe('5554991112222')->and($pet->lid)->toBe('120363999@lid');

    // Only a real "no" is refused.
    $this->actingAs($owner)
        ->postJson('/api/contacts', ['name' => 'Nada', 'phone_number' => '5511900000000', 'connection_id' => $api->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('phone_number');
});
