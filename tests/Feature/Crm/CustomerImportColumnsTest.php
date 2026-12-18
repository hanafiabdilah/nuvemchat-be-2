<?php

use App\Models\CrmCustomField;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\CrmFixtures;

/*
 * Every workspace's spreadsheet is different: the import describes each column
 * so an unknown one can be mapped, turned into a custom field or left out, and
 * remembers what was chosen for the next file with the same columns.
 */

uses(RefreshDatabase::class);

function importColumnsUser(?\App\Models\Tenant $tenant = null): User
{
    return CrmFixtures::user([...CrmFixtures::ALL, ...CrmFixtures::INSIGHTS], $tenant);
}

function importColumnsPreview($test, User $user, string $csv): array
{
    return $test->actingAs($user)->post('/api/customers/import/preview', [
        'file' => UploadedFile::fake()->createWithContent('clientes.csv', $csv),
    ])->assertOk()->json();
}

function importColumnsCommit($test, User $user, array $preview, array $mapping, array $ignored = []): array
{
    return $test->actingAs($user)->postJson('/api/customers/import', [
        'token' => $preview['token'], 'mapping' => $mapping, 'on_match' => 'fill', 'ignored_columns' => $ignored,
    ])->assertOk()->json();
}

const IMPORT_COLUMNS_CSV = "Nome,Aniversário,Cliente VIP,Valor gasto,CEP,Site,Plano\n"
    ."Ana,25/12/1990,Sim,\"1.234,56\",01310-100,www.ana.example,Ouro\n"
    ."Beto,03/04/1985,Não,\"12,5\",04001-000,https://beto.example,Prata\n"
    ."Caio,1979-07-30,sim,980,20040-002,,Ouro\n"
    ."Duda,,não,\"2.000\",30140-071,,Prata\n";

test('each column is described: some values and the kind of field it looks like', function () {
    $columns = importColumnsPreview($this, importColumnsUser(), IMPORT_COLUMNS_CSV)['columns'];

    expect(array_column($columns, 'type'))->toBe(['text', 'date', 'boolean', 'number', 'text', 'url', 'select'])
        ->and($columns[6]['options'])->toBe(['Ouro', 'Prata'])
        ->and($columns[1]['samples'])->toBe(['25/12/1990', '03/04/1985', '1979-07-30'])
        // Leading zeros are kept: a zip code is not a quantity.
        ->and($columns[4]['type'])->toBe('text');
});

test('a field created during the import receives the column, read the way it was typed', function () {
    $user = importColumnsUser();
    $preview = importColumnsPreview($this, $user, IMPORT_COLUMNS_CSV);

    expect($preview['mapping']['name'])->toBe(0);

    foreach ([['Aniversário', 'date'], ['Cliente VIP', 'boolean'], ['Valor gasto', 'number']] as [$label, $type]) {
        $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => $label, 'type' => $type])->assertCreated();
    }
    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'Plano', 'type' => 'select', 'options' => ['Ouro', 'Prata']])->assertCreated();

    $keys = CrmCustomField::pluck('key', 'label');
    $report = importColumnsCommit($this, $user, $preview, [
        ...$preview['mapping'],
        'custom.'.$keys['Aniversário'] => 1,
        'custom.'.$keys['Cliente VIP'] => 2,
        'custom.'.$keys['Valor gasto'] => 3,
        'custom.'.$keys['Plano'] => 6,
    ]);

    expect($report['created'])->toBe(4)->and($report['rows'])->toBe([]);

    $fields = fn (string $name) => Customer::firstWhere('name', $name)->custom_fields;
    expect($fields('Ana'))->toMatchArray([$keys['Aniversário'] => '1990-12-25', $keys['Cliente VIP'] => true, $keys['Valor gasto'] => 1234.56, $keys['Plano'] => 'Ouro'])
        ->and($fields('Beto'))->toMatchArray([$keys['Aniversário'] => '1985-04-03', $keys['Cliente VIP'] => false, $keys['Valor gasto'] => 12.5])
        ->and($fields('Caio')[$keys['Aniversário']])->toBe('1979-07-30')
        ->and($fields('Duda')[$keys['Valor gasto']])->toBe(2000);
});

test('the next file with the same columns is mapped the same way, whatever their order', function () {
    $user = importColumnsUser();
    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'Data de nascimento', 'type' => 'date'])->assertCreated();
    $key = CrmCustomField::value('key');

    $first = importColumnsPreview($this, $user, IMPORT_COLUMNS_CSV);
    expect($first['remembered'])->toBe([])->and($first['ignored_columns'])->toBe([]);

    // Aniversário → the birthday field, CEP left out on purpose, the rest as guessed.
    importColumnsCommit($this, $user, $first, [...$first['mapping'], 'custom.'.$key => 1], [4]);

    $again = importColumnsPreview($this, $user, "Plano,CEP,Coluna nova,Nome,Aniversário\nOuro,01310-100,x,Eva,01/02/2000\n");

    expect($again['mapping']['custom.'.$key])->toBe(4)
        ->and($again['mapping']['name'])->toBe(3)
        ->and($again['remembered'])->toContain('custom.'.$key, 'name')
        ->and($again['ignored_columns'])->toBe([1]);

    // Taking a column away from where it used to go forgets it.
    importColumnsCommit($this, $user, $again, [...$again['mapping'], 'custom.'.$key => null]);
    expect(importColumnsPreview($this, $user, "Aniversário,Nome\n01/02/2000,Eva\n")['mapping']['custom.'.$key])->toBeNull();
});

test('what one workspace remembers is not another\'s, and a deleted field is passed over', function () {
    $user = importColumnsUser();
    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'Nascimento', 'type' => 'date'])->assertCreated();
    $field = CrmCustomField::first();

    $preview = importColumnsPreview($this, $user, IMPORT_COLUMNS_CSV);
    importColumnsCommit($this, $user, $preview, [...$preview['mapping'], 'custom.'.$field->key => 1]);
    expect(DB::table('crm_import_columns')->where('tenant_id', $user->tenant_id)->count())->toBeGreaterThan(0);

    $other = importColumnsUser();
    expect(importColumnsPreview($this, $other, IMPORT_COLUMNS_CSV)['remembered'])->toBe([]);

    $field->delete();
    $after = importColumnsPreview($this, $user, IMPORT_COLUMNS_CSV);
    expect($after['mapping'])->not->toHaveKey('custom.'.$field->key)
        ->and($after['mapping']['name'])->toBe(0);
});

test('a preview alone remembers nothing', function () {
    $user = importColumnsUser();
    importColumnsPreview($this, $user, IMPORT_COLUMNS_CSV);

    expect(DB::table('crm_import_columns')->count())->toBe(0);
});

test('a column that fed two fields remembers both, so the next file keeps its name and phone', function () {
    $user = importColumnsUser();
    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'Telefone fixo', 'type' => 'text'])->assertCreated();
    $key = CrmCustomField::value('key');

    $csv = "Nome,Telefone,Status\nAna,11999990001,Ativo\nBeto,11999990002,Ativo\n";
    $first = importColumnsPreview($this, $user, $csv);
    expect($first['mapping']['phone'])->toBe(1);

    // Telefone goes to the phone and to "Telefone fixo"; Nome only to the name.
    importColumnsCommit($this, $user, $first, [...$first['mapping'], 'custom.'.$key => 1]);

    expect(DB::table('crm_import_columns')->where('header', 'telefone')->orderBy('field')->pluck('field')->all())
        ->toBe(['custom.'.$key, 'phone']);

    $again = importColumnsPreview($this, $user, "Status,Telefone,Nome\nAtivo,11999990003,Caio\n");

    expect($again['mapping']['phone'])->toBe(1)
        ->and($again['mapping']['custom.'.$key])->toBe(1)
        ->and($again['mapping']['name'])->toBe(2)
        ->and($again['remembered'])->toContain('phone', 'custom.'.$key, 'name');
});

test('a remembered choice the column\'s values no longer fit is passed over, and the column guessed anew', function () {
    $user = importColumnsUser();
    $now = now();
    // What an import made before this fix could leave behind: the names column
    // remembered as the phone, the phones column as the e-mail.
    DB::table('crm_import_columns')->insert([
        ['tenant_id' => $user->tenant_id, 'entity' => 'customer', 'header' => 'nome', 'field' => 'phone', 'created_at' => $now, 'updated_at' => $now],
        ['tenant_id' => $user->tenant_id, 'entity' => 'customer', 'header' => 'celular', 'field' => 'email', 'created_at' => $now, 'updated_at' => $now],
    ]);

    $preview = importColumnsPreview($this, $user, "Nome,Celular\nAna,11999990001\nBeto,11999990002\n");

    expect($preview['mapping']['name'])->toBe(0)
        ->and($preview['mapping']['phone'])->toBe(1)
        ->and($preview['mapping']['email'])->toBeNull()
        ->and($preview['remembered'])->toBe([])
        ->and($preview['mismatched'])->toBe([['field' => 'phone', 'column' => 0], ['field' => 'email', 'column' => 1]]);
});

test('the preview also maps the file as if nothing were remembered', function () {
    $user = importColumnsUser();
    $first = importColumnsPreview($this, $user, "Cliente,Contato,Vendedor\nLoja A,Ana,Bia\n");
    expect($first['guessed'])->toBe($first['mapping'])
        ->and($first['mapping']['name'])->toBe(0)
        ->and($first['mapping']['owner'])->toBe(2);

    // The name taken from Contato, Cliente and Vendedor left out, on purpose.
    importColumnsCommit($this, $user, $first, [...$first['mapping'], 'name' => 1, 'owner' => null], [0, 2]);

    $again = importColumnsPreview($this, $user, "Cliente,Contato,Vendedor\nLoja B,Caio,Bia\n");

    expect($again['mapping']['name'])->toBe(1)
        ->and($again['mapping']['owner'])->toBeNull()
        ->and($again['ignored_columns'])->toBe([0, 2])
        ->and($again['guessed']['name'])->toBe(0)
        ->and($again['guessed']['owner'])->toBe(2);
});
