<?php

use App\Enums\Crm\ActivityType;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CrmActivity;
use App\Models\CrmImportBatch;
use App\Models\CrmTask;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use App\Services\Crm\CrmTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\CrmFixtures;

/*
 * A wrong spreadsheet is taken back as a whole: every import is a batch, the
 * records it created carry it, and undoing it deletes those — except the ones
 * the team has already used, which stay and are counted with the reason.
 */

uses(RefreshDatabase::class);

function undoUser(?\App\Models\Tenant $tenant = null, array $extra = []): User
{
    return CrmFixtures::user([...CrmFixtures::ALL, ...CrmFixtures::SALES_ADMIN, ...CrmFixtures::INSIGHTS, ...$extra], $tenant);
}

function undoImport($test, User $user, string $csv, string $kind = 'customers', string $file = 'clientes.csv'): array
{
    $preview = $test->actingAs($user)->post("/api/{$kind}/import/preview", [
        'file' => UploadedFile::fake()->createWithContent($file, $csv),
    ])->assertOk()->json();

    return $test->actingAs($user)->postJson("/api/{$kind}/import", [
        'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill',
    ])->assertOk()->json();
}

const UNDO_CSV = "Nome,Telefone\nAna,5511900000001\nBeto,5511900000002\nCaio,5511900000003\nDuda,5511900000004\nEva,5511900000005\n";

test('an import is a batch, and only what it created carries it', function () {
    $user = undoUser();
    $existing = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Ana', 'phone' => '5511900000001', 'status' => 'new']);

    $report = undoImport($this, $user, UNDO_CSV, file: 'feira-dezembro.csv');

    $batch = CrmImportBatch::query()->findOrFail($report['batch_id']);

    expect($batch->kind)->toBe('customers')
        ->and($batch->file_name)->toBe('feira-dezembro.csv')
        ->and((int) $batch->user_id)->toBe((int) $user->id)
        ->and($batch->created_count)->toBe(4)
        // Ana already existed: what the import changed in her is not its to take back.
        ->and($existing->refresh()->import_batch_id)->toBeNull()
        ->and(Customer::query()->where('import_batch_id', $batch->id)->count())->toBe(4)
        ->and(AuditLog::query()->where('action', 'crm.import')->first()->metadata['batch_id'])->toBe($batch->id);
});

test('an import that changed nothing leaves no batch', function () {
    $user = undoUser();
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Ana', 'phone' => '5511900000001', 'status' => 'new']);

    $report = undoImport($this, $user, "Nome,Telefone\nAna,5511900000001\n");

    expect($report['batch_id'])->toBeNull()
        ->and(CrmImportBatch::query()->count())->toBe(0);
});

test('the history lists the imports of that kind with what is still there', function () {
    $user = undoUser();
    $report = undoImport($this, $user, UNDO_CSV);
    Customer::query()->where('name', 'Eva')->delete();

    $this->actingAs($user)->getJson('/api/crm/imports?kind=customers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $report['batch_id'])
        ->assertJsonPath('data.0.created_count', 5)
        ->assertJsonPath('data.0.remaining', 4)
        ->assertJsonPath('data.0.user.name', $user->name);

    $this->actingAs($user)->getJson('/api/crm/imports?kind=leads')->assertOk()->assertJsonCount(0, 'data');
});

test('undoing deletes what was created and keeps what the team already used', function () {
    $user = undoUser();
    $report = undoImport($this, $user, UNDO_CSV."Fabi,5511900000006\n");
    $named = fn (string $name) => Customer::query()->where('name', $name)->firstOrFail();
    $connection = Connection::create([
        'tenant_id' => $user->tenant_id, 'channel' => 'whatsapp_proxyhub', 'name' => 'Vendas', 'status' => 'active', 'credentials' => [],
    ]);
    $contactOf = fn (Customer $customer, string $phone) => Contact::create([
        'tenant_id' => $user->tenant_id, 'customer_id' => $customer->id, 'external_id' => $phone,
        'channel' => 'whatsapp_proxyhub', 'name' => $customer->name, 'name_source' => 'phonebook',
    ]);

    // Beto wrote in on WhatsApp, Caio got a lead, Duda a task, Eva a note.
    $beto = $contactOf($named('Beto'), '5511900000002');
    Conversation::create(['contact_id' => $beto->id, 'connection_id' => $connection->id, 'external_id' => '5511900000002', 'status' => 'resolved']);
    Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $named('Caio')->id, 'title' => 'Caio', 'status' => 'new']);
    CrmTask::create(['tenant_id' => $user->tenant_id, 'title' => 'Ligar', 'customer_id' => $named('Duda')->id]);
    CrmTimeline::record($named('Eva'), ActivityType::Note->value, $user, ['body' => 'Quer orçamento']);
    // Fabi is only a number saved on the connected phone: nobody talked to her.
    $fabi = $contactOf($named('Fabi'), '5511900000006');

    $this->actingAs($user)->getJson("/api/crm/imports/{$report['batch_id']}/undo")
        ->assertOk()
        ->assertJsonPath('delete.customers', 2)
        ->assertJsonPath('relinked', 1)
        ->assertJsonPath('skipped.talked', 1)
        ->assertJsonPath('skipped.sales', 1)
        ->assertJsonPath('skipped.tasks', 1)
        ->assertJsonPath('skipped.notes', 1);

    // The preview wrote nothing.
    expect(Customer::query()->count())->toBe(6);

    $this->actingAs($user)->postJson("/api/crm/imports/{$report['batch_id']}/undo")
        ->assertOk()
        ->assertJsonPath('result.deleted.customers', 2)
        ->assertJsonPath('result.relinked', 1)
        ->assertJsonPath('data.remaining', 4)
        ->assertJsonPath('data.undone_by.name', $user->name);

    // Fabi stays as the address book has her, without what the file said.
    $fabiNow = $fabi->refresh()->customer;

    expect(Customer::query()->where('import_batch_id', $report['batch_id'])->orderBy('name')->pluck('name')->all())->toBe(['Beto', 'Caio', 'Duda', 'Eva'])
        ->and(Customer::query()->where('name', 'Ana')->exists())->toBeFalse()
        ->and($fabiNow)->not->toBeNull()
        ->and($fabiNow->import_batch_id)->toBeNull()
        ->and($fabiNow->source)->toBe('whatsapp_proxyhub')
        ->and(CrmImportBatch::query()->find($report['batch_id'])->undone_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'crm.import.undone')->exists())->toBeTrue();

    // Once.
    $this->actingAs($user)->postJson("/api/crm/imports/{$report['batch_id']}/undo")
        ->assertStatus(409)
        ->assertJsonPath('code', 'import_already_undone');
});

test('undoing a leads import takes the leads and the customers made with them', function () {
    $user = undoUser();
    $known = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Seu Zé', 'phone' => '5511911110002', 'status' => 'customer']);
    $csv = "Empresa,Contato,WhatsApp\nPadaria Sol,Marta,5511911110001\nMercado Lua,,5511911110002\nOficina Norte,João,5511911110003\n";

    $report = undoImport($this, $user, $csv, 'leads');

    expect(Lead::query()->count())->toBe(3)
        ->and(Customer::query()->count())->toBe(3);

    $this->actingAs($user)->postJson("/api/crm/imports/{$report['batch_id']}/undo")
        ->assertOk()
        ->assertJsonPath('result.deleted.leads', 3)
        ->assertJsonPath('result.deleted.customers', 2);

    // The customer who was already here stays.
    expect(Lead::query()->count())->toBe(0)
        ->and(Customer::query()->pluck('id')->all())->toBe([$known->id]);
});

test('undoing needs permission to delete what the import made', function () {
    $owner = undoUser();
    $report = undoImport($this, $owner, UNDO_CSV);
    $importer = CrmFixtures::user([...CrmFixtures::SALES, ...CrmFixtures::INSIGHTS], $owner->tenant, 'Bruno');

    $this->actingAs($importer)->postJson("/api/crm/imports/{$report['batch_id']}/undo")->assertForbidden();

    expect(Customer::query()->count())->toBe(5);
});

test('another workspace\'s import is not found', function () {
    $owner = undoUser();
    $report = undoImport($this, $owner, UNDO_CSV);
    $stranger = undoUser();

    $this->actingAs($stranger)->getJson("/api/crm/imports/{$report['batch_id']}/undo")->assertNotFound();
    $this->actingAs($stranger)->postJson("/api/crm/imports/{$report['batch_id']}/undo")->assertNotFound();
});

describe('older imports', function () {
    /** A customer as an import before batches made it: a "created" entry by the person who ran it. */
    function undoLegacyCustomer(User $by, string $name, string $source, \Carbon\CarbonInterface $at): Customer
    {
        $customer = Customer::create(['tenant_id' => $by->tenant_id, 'name' => $name, 'status' => 'new', 'source' => $source]);
        $customer->forceFill(['created_at' => $at])->saveQuietly();
        CrmActivity::query()->create([
            'tenant_id' => $by->tenant_id, 'subject_type' => 'customer', 'subject_id' => $customer->id,
            'customer_id' => $customer->id, 'type' => 'created', 'user_id' => $by->id, 'occurred_at' => $at,
        ]);

        return $customer;
    }

    test('are grouped from the audit trail, and only when asked to write', function () {
        $user = undoUser();
        $colleague = CrmFixtures::user(CrmFixtures::ALL, $user->tenant, 'Bruno');
        $finished = now()->subDays(3)->startOfMinute();

        $imported = [
            undoLegacyCustomer($user, 'Ana', 'import', $finished->copy()->subSeconds(20)),
            // A source column in the file: still the import's.
            undoLegacyCustomer($user, 'Beto', 'Feira', $finished->copy()->subSeconds(10)),
        ];
        // Same minutes, but made by hand, by somebody else, or long before.
        undoLegacyCustomer($user, 'Caio', 'manual', $finished->copy()->subSeconds(5));
        undoLegacyCustomer($colleague, 'Duda', 'import', $finished->copy()->subSeconds(5));
        undoLegacyCustomer($user, 'Eva', 'import', $finished->copy()->subHour());

        AuditLog::record('crm.import', 'Imported CRM customers', ['tenant_id' => $user->tenant_id, 'created' => 2, 'updated' => 0, 'skipped' => 0], $user);
        $audit = AuditLog::query()->latest('id')->first();
        $audit->forceFill(['created_at' => $finished])->saveQuietly();

        $this->artisan('crm:backfill-import-batches', ['--dry-run' => true])->assertSuccessful();

        expect(CrmImportBatch::query()->count())->toBe(0);

        $this->artisan('crm:backfill-import-batches')->assertSuccessful();

        $batch = CrmImportBatch::query()->sole();

        expect($batch->reconstructed)->toBeTrue()
            ->and($batch->audit_log_id)->toBe($audit->id)
            ->and((int) $batch->user_id)->toBe((int) $user->id)
            ->and($batch->created_at->equalTo($finished))->toBeTrue()
            ->and(Customer::query()->where('import_batch_id', $batch->id)->orderBy('name')->pluck('name')->all())
            ->toBe(collect($imported)->pluck('name')->sort()->values()->all());

        // Twice is once.
        $this->artisan('crm:backfill-import-batches')->assertSuccessful();

        expect(CrmImportBatch::query()->count())->toBe(1);
    });
});
