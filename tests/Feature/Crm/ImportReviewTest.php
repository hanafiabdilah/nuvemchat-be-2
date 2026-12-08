<?php

use App\Enums\Crm\LeadStatus;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\CrmFixtures;

/*
 * Nothing goes into the CRM on upload: the person sees what each row would
 * do, corrects or takes out rows, and only then imports. Leads come in the
 * same way, from CRM › Leads.
 */

uses(RefreshDatabase::class);

function reviewUser(?\App\Models\Tenant $tenant = null): User
{
    return CrmFixtures::user([...CrmFixtures::ALL, ...CrmFixtures::SALES, ...CrmFixtures::INSIGHTS], $tenant);
}

function reviewPreview($test, User $user, string $csv, string $kind = 'customers'): array
{
    return $test->actingAs($user)->post("/api/{$kind}/import/preview", [
        'file' => UploadedFile::fake()->createWithContent('arquivo.csv', $csv),
    ])->assertOk()->json();
}

test('the review says what every row would do and writes nothing', function () {
    $user = reviewUser();
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Ana Velha', 'phone' => '5511900000001', 'status' => 'new']);
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Beto', 'phone' => '5511900000002', 'job_title' => 'Gerente', 'status' => 'new']);

    $csv = "Nome,Telefone,Cargo\n"
        ."Ana,5511900000001,Dona\n"       // existing, fills an empty job title
        ."Beto,5511900000002,Gerente\n"   // existing, nothing to fill
        ."Caio,5511900000003,\n"          // new
        .",5511900000004,\n"              // no name
        ."Caio de novo,5511900000003,\n"; // same phone as the row above it
    $preview = reviewPreview($this, $user, $csv);

    $review = $this->actingAs($user)->postJson('/api/customers/import/review', [
        'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill',
    ])->assertOk()->json();

    expect(array_column($review['rows'], 'status'))->toBe(['update', 'unchanged', 'create', 'error', 'duplicate'])
        ->and($review['rows'][0]['match'])->toMatchArray(['name' => 'Ana Velha'])
        ->and($review['rows'][0]['changes'])->toBe(['job_title'])
        ->and($review['rows'][4]['duplicate_of'])->toBe(4)
        ->and($review['totals'])->toMatchArray(['create' => 1, 'update' => 1, 'unchanged' => 1, 'error' => 1, 'duplicate' => 1])
        ->and(Customer::query()->count())->toBe(2)
        ->and(Customer::where('name', 'Ana Velha')->value('job_title'))->toBeNull();
});

test('a corrected row is checked again, and only the rows kept are imported', function () {
    $user = reviewUser();
    $csv = "Nome,Telefone\nAna,5511900000001\n,5511900000002\nCaio,5511900000003\n";
    $preview = reviewPreview($this, $user, $csv);
    $choices = ['token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill'];

    // The row without a name gets one, and only that row comes back.
    $fixed = $this->actingAs($user)->postJson('/api/customers/import/review', [
        ...$choices, 'edits' => ['1' => ['name' => 'Bia']], 'rows' => [1],
    ])->assertOk()->json();

    expect($fixed['rows'])->toHaveCount(1)
        ->and($fixed['rows'][0])->toMatchArray(['index' => 1, 'status' => 'create', 'edited' => ['name']])
        ->and($fixed['totals']['create'])->toBe(3);

    // Caio is taken out on the review screen.
    $report = $this->actingAs($user)->postJson('/api/customers/import', [
        ...$choices, 'edits' => ['1' => ['name' => 'Bia']], 'skip_rows' => [2],
    ])->assertOk()->json();

    expect($report['created'])->toBe(2)
        ->and(Customer::query()->orderBy('name')->pluck('name')->all())->toBe(['Ana', 'Bia']);
});

test('a read file waits for its review: the import after it still works', function () {
    $user = reviewUser();
    $preview = reviewPreview($this, $user, "Nome\nAna\n");
    $choices = ['token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill'];

    $this->actingAs($user)->postJson('/api/customers/import/review', $choices)->assertOk();
    $this->actingAs($user)->postJson('/api/customers/import/review', $choices)->assertOk();
    $this->actingAs($user)->postJson('/api/customers/import', $choices)->assertOk()->assertJsonPath('created', 1);
    // Used up by the import.
    $this->actingAs($user)->postJson('/api/customers/import/review', $choices)->assertUnprocessable()->assertJsonValidationErrorFor('token');
});

describe('leads', function () {
    beforeEach(function () {
        $this->csv = "Empresa,Contato,WhatsApp,CNPJ,Site,Segmento,Grupo,Valor,Cidade\n"
            ."Padaria Sol,Marta,5511911110001,12.345.678/0001-90,www.padariasol.example,Padaria,Feira SP,\"1.500,00\",São Paulo\n"
            ."Mercado Lua,,5511911110002,,,Mercado,Feira SP,,Santos\n"
            ."Oficina Norte,João,5511911110003,98.765.432/0001-10,instagram.com/oficinanorte,Oficina,,300,Campinas\n";
    });

    test('columns are read as a business: name, contact person, tax id, site', function () {
        $preview = reviewPreview($this, reviewUser(), $this->csv, 'leads');

        expect($preview['mapping'])->toMatchArray([
            'title' => 0, 'contact_name' => 1, 'phone' => 2, 'tax_id' => 3, 'website' => 4,
            'industry' => 5, 'group' => 6, 'value' => 7,
        ])
            // A city is not an address: it is asked about, not guessed.
            ->and($preview['mapping']['address'])->toBeNull();
    });

    test('a lead comes with a prospect customer, in the group named in the file', function () {
        $user = reviewUser();
        $known = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Seu Zé', 'phone' => '5511911110002', 'status' => 'customer']);
        $preview = reviewPreview($this, $user, $this->csv, 'leads');
        $choices = ['token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill'];

        $review = $this->actingAs($user)->postJson('/api/leads/import/review', $choices)->assertOk()->json();

        expect(array_column($review['rows'], 'status'))->toBe(['create', 'create', 'create'])
            // A group the workspace does not have yet is said once, above the rows.
            ->and($review['notices'])->toHaveCount(1)
            ->and($review['notices'][0])->toContain('Feira SP')
            ->and($review['rows'][0]['notes'])->toBe([])
            ->and(implode(' ', $review['rows'][1]['notes']))->toContain('Seu Zé')
            ->and($review['rows'][0]['values']['value'])->toBe(150000)
            ->and(Lead::query()->count())->toBe(0)
            ->and(LeadGroup::query()->count())->toBe(0);

        $report = $this->actingAs($user)->postJson('/api/leads/import', $choices)->assertOk()->json();

        expect($report['created'])->toBe(3);

        $sol = Lead::query()->where('title', 'Padaria Sol')->firstOrFail();
        $lua = Lead::query()->where('title', 'Mercado Lua')->firstOrFail();

        expect($sol->customer->name)->toBe('Marta')
            ->and($sol->customer->status->value)->toBe('prospect')
            ->and($sol->value_cents)->toBe(150000)
            ->and($sol->website)->toBe('https://www.padariasol.example')
            ->and($sol->status)->toBe(LeadStatus::New)
            ->and($sol->source)->toBe('import')
            ->and($sol->group->name)->toBe('Feira SP')
            ->and($lua->group_id)->toBe($sol->group_id)
            // The person the CRM already had, not a second one.
            ->and($lua->customer_id)->toBe($known->id)
            ->and(Customer::query()->count())->toBe(3);
    });

    test('the same business is recognised by its tax id or site, and filled in', function () {
        $user = reviewUser();
        $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'prospect']);
        $existing = Lead::create([
            'tenant_id' => $user->tenant_id, 'customer_id' => $customer->id, 'title' => 'Padaria do Sol',
            'tax_id' => '12345678000190', 'status' => 'contacted', 'owner_user_id' => $user->id,
        ]);
        $preview = reviewPreview($this, $user, $this->csv, 'leads');
        $choices = ['token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill'];

        $review = $this->actingAs($user)->postJson('/api/leads/import/review', $choices)->assertOk()->json();

        expect($review['rows'][0]['status'])->toBe('update')
            ->and($review['rows'][0]['match'])->toBe(['id' => $existing->id, 'name' => 'Padaria do Sol'])
            ->and($review['rows'][0]['changes'])->toContain('website', 'value', 'industry');

        $this->actingAs($user)->postJson('/api/leads/import', $choices)->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('created', 2);

        $existing->refresh();
        // Filled in, never renamed or moved back a status.
        expect($existing->title)->toBe('Padaria do Sol')
            ->and($existing->status)->toBe(LeadStatus::Contacted)
            ->and($existing->website)->toBe('https://www.padariasol.example');
    });

    test('imported from a group page, every lead goes to that group', function () {
        $user = reviewUser();
        $group = LeadGroup::create(['tenant_id' => $user->tenant_id, 'name' => 'Lojas do centro']);
        $preview = reviewPreview($this, $user, $this->csv, 'leads');

        $this->actingAs($user)->postJson('/api/leads/import', [
            'token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill', 'group_id' => $group->id,
        ])->assertOk()->assertJsonPath('created', 3);

        expect(Lead::query()->pluck('group_id')->unique()->all())->toBe([$group->id])
            ->and(LeadGroup::query()->count())->toBe(1);
    });

    test('columns are remembered apart from customer imports', function () {
        $user = reviewUser();
        $preview = reviewPreview($this, $user, $this->csv, 'leads');
        $this->actingAs($user)->postJson('/api/leads/import', [
            'token' => $preview['token'], 'mapping' => [...$preview['mapping'], 'contact_name' => null], 'on_match' => 'fill',
            'ignored_columns' => [1, 8],
        ])->assertOk();

        expect(DB::table('crm_import_columns')->where('entity', 'lead')->where('header', 'contato')->value('field'))->toBe('')
            ->and(DB::table('crm_import_columns')->where('entity', 'customer')->count())->toBe(0);

        // The customer import of the same file still guesses for itself.
        expect(reviewPreview($this, $user, $this->csv)['remembered'])->toBe([]);
    });

    test('importing leads needs the right to manage leads', function () {
        $user = CrmFixtures::user(['leads.view', 'crm-data.import']);

        $this->actingAs($user)->post('/api/leads/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('a.csv', $this->csv),
        ])->assertForbidden();
    });
});
