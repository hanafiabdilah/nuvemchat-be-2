<?php

use App\Events\CrmChanged;
use App\Events\CrmNotice;
use App\Models\Company;
use App\Models\CrmCustomField;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadGroup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\CrmFixtures;

/*
 * Leads are the business itself, organised into groups; the Companies page
 * is gone and its data became groups (2026_12_07_000100).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([CrmChanged::class, CrmNotice::class]);
});

function groupLeadUser(?Tenant $tenant = null, string $name = 'Ana'): App\Models\User
{
    return CrmFixtures::user([...CrmFixtures::SALES_ADMIN, 'crm-settings.manage'], $tenant, $name);
}

test('a lead carries the business details, its own fields and a group typed by name', function () {
    $user = groupLeadUser();
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);
    CrmCustomField::create(['tenant_id' => $user->tenant_id, 'entity' => 'lead', 'key' => 'branches', 'label' => 'Branches', 'type' => 'number']);

    $id = $this->actingAs($user)->postJson('/api/leads', [
        'title' => 'Padaria Central', 'customer_id' => $customer->id,
        'tax_id' => ' 11.222.333/0001-81 ', 'website' => 'padariacentral.com.br', 'email' => 'contato@padaria.com.br',
        'phone' => '5554999990000', 'address' => 'Rua A, 10', 'industry' => 'Padaria',
        'group_name' => 'Rede Central', 'custom_fields' => ['branches' => 3],
    ])->assertCreated()
        ->assertJsonPath('data.tax_id', '11.222.333/0001-81')
        ->assertJsonPath('data.group.name', 'Rede Central')
        ->assertJsonPath('data.custom_fields.branches', 3)
        ->json('data.id');

    // The same name (case ignored) reuses the group instead of making a second one.
    $this->actingAs($user)->postJson('/api/leads', ['title' => 'Padaria Norte', 'customer_id' => $customer->id, 'group_name' => 'rede central'])
        ->assertCreated();
    expect(LeadGroup::where('tenant_id', $user->tenant_id)->count())->toBe(1);

    $this->actingAs($user)->getJson("/api/leads/{$id}")
        ->assertOk()
        ->assertJsonPath('data.website', 'padariacentral.com.br')
        ->assertJsonPath('custom_field_definitions.0.key', 'branches');

    $this->actingAs($user)->putJson("/api/leads/{$id}", ['custom_fields' => ['nope' => 1]])
        ->assertJsonValidationErrors('custom_fields.nope');

    $this->actingAs($user)->putJson("/api/leads/{$id}", ['group_id' => null, 'website' => ''])
        ->assertOk()
        ->assertJsonPath('data.group', null)
        ->assertJsonPath('data.website', null);
});

test('groups list their visible leads with counts and the open value, and filter the lead list', function () {
    $user = groupLeadUser();
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);

    $group = $this->actingAs($user)->postJson('/api/lead-groups', ['name' => 'Feira 2026'])->assertCreated()->json('data');
    $this->actingAs($user)->postJson('/api/leads', ['title' => 'A', 'customer_id' => $customer->id, 'group_id' => $group['id'], 'value_cents' => 1000])->assertCreated();
    $this->actingAs($user)->postJson('/api/leads', ['title' => 'B', 'customer_id' => $customer->id, 'group_id' => $group['id'], 'value_cents' => 500, 'status' => 'disqualified'])->assertCreated();
    $this->actingAs($user)->postJson('/api/leads', ['title' => 'C', 'customer_id' => $customer->id])->assertCreated();

    $this->actingAs($user)->getJson('/api/lead-groups')
        ->assertOk()
        ->assertJsonPath('data.0.leads_count', 2)
        ->assertJsonPath('data.0.open_leads_count', 1)
        ->assertJsonPath('data.0.open_value_cents', 1000);

    $this->actingAs($user)->getJson("/api/lead-groups/{$group['id']}")->assertOk()->assertJsonCount(2, 'leads');
    expect($this->actingAs($user)->getJson("/api/leads?group={$group['id']}")->json('data.*.title'))->toEqualCanonicalizing(['A', 'B'])
        ->and($this->actingAs($user)->getJson('/api/leads?group=none')->json('data.*.title'))->toBe(['C']);

    // Deleting the group keeps its leads, ungrouped.
    $this->actingAs($user)->deleteJson("/api/lead-groups/{$group['id']}")->assertOk();
    expect(Lead::where('tenant_id', $user->tenant_id)->count())->toBe(3)
        ->and(Lead::whereNotNull('group_id')->count())->toBe(0);
});

test('leads move between groups in bulk, and another workspace\'s group is refused', function () {
    $user = groupLeadUser();
    $stranger = groupLeadUser(name: 'Zed');
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);
    $mine = LeadGroup::create(['tenant_id' => $user->tenant_id, 'name' => 'Sul']);
    $theirs = LeadGroup::create(['tenant_id' => $stranger->tenant_id, 'name' => 'Norte']);

    $ids = collect(['A', 'B'])->map(fn ($t) => $this->actingAs($user)->postJson('/api/leads', ['title' => $t, 'customer_id' => $customer->id])->json('data.id'))->all();

    $this->actingAs($user)->postJson('/api/leads/bulk', ['ids' => $ids, 'action' => 'set_group', 'value' => $mine->id])->assertOk();
    expect(Lead::whereIn('id', $ids)->pluck('group_id')->unique()->all())->toBe([$mine->id]);

    $this->actingAs($user)->putJson("/api/leads/{$ids[0]}", ['group_id' => $theirs->id])->assertJsonValidationErrors('group_id');
    $this->actingAs($user)->getJson("/api/lead-groups/{$theirs->id}")->assertNotFound();
    $this->actingAs($user)->putJson("/api/lead-groups/{$theirs->id}", ['name' => 'x'])->assertNotFound();
});

test('lead scoring counts a lead in a group, and the business\'s own e-mail', function () {
    $user = groupLeadUser();
    $user->tenant->forceFill(['crm_lead_scoring' => ['enabled' => true, 'rules' => [
        ['criterion' => 'in_group', 'points' => 20],
        ['criterion' => 'has_email', 'points' => 10],
    ]]])->save();
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);

    $this->actingAs($user)->postJson('/api/leads', ['title' => 'A', 'customer_id' => $customer->id, 'group_name' => 'Sul', 'email' => 'a@loja.com'])
        ->assertCreated()
        ->assertJsonPath('data.score', 30);
});

test('companies with customers become groups: the leads of their people join them and take the company\'s details', function () {
    $user = groupLeadUser();
    $company = Company::create(['tenant_id' => $user->tenant_id, 'name' => 'Grupo Aurora', 'website' => 'https://aurora.com.br',
        'phone' => '551130000000', 'industry' => 'Varejo', 'custom_fields' => ['cnpj' => '123'], 'owner_user_id' => $user->id]);
    $empty = Company::create(['tenant_id' => $user->tenant_id, 'name' => 'Sem ninguém']);
    $person = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Rita', 'status' => 'new', 'company_id' => $company->id]);
    $loner = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Sol', 'status' => 'new']);
    $lead = Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $person->id, 'title' => 'Aurora', 'phone' => '5511999990000']);
    $other = Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $loner->id, 'title' => 'Sol']);
    $field = CrmCustomField::create(['tenant_id' => $user->tenant_id, 'entity' => 'company', 'key' => 'cnpj', 'label' => 'CNPJ', 'type' => 'text']);
    $user->tenant->forceFill(['crm_lead_scoring' => ['enabled' => true, 'rules' => [['criterion' => 'has_company', 'points' => 15]]]])->save();

    $migration = require database_path('migrations/2026_12_07_000100_create_crm_lead_groups.php');
    (fn () => $this->convertCompanies())->call($migration);
    \DB::table('crm_custom_fields')->where('entity', 'company')->update(['entity' => 'lead']);
    (fn () => $this->renameScoringCriterion('has_company', 'in_group'))->call($migration);

    $group = LeadGroup::where('company_id', $company->id)->first();
    expect($group->name)->toBe('Grupo Aurora')
        ->and($group->owner_user_id)->toBe($user->id)
        // A company nobody works for would only be an empty group.
        ->and(LeadGroup::where('company_id', $empty->id)->exists())->toBeFalse();

    $lead->refresh();
    expect($lead->group_id)->toBe($group->id)
        // Its own phone is kept; what it did not have comes from the company.
        ->and($lead->phone)->toBe('5511999990000')
        ->and($lead->website)->toBe('https://aurora.com.br')
        ->and($lead->industry)->toBe('Varejo')
        ->and($lead->custom_fields)->toBe(['cnpj' => '123'])
        ->and($other->fresh()->group_id)->toBeNull()
        ->and($field->fresh()->entity)->toBe('lead')
        ->and($user->tenant->fresh()->crm_lead_scoring['rules'][0]['criterion'])->toBe('in_group');
});

test('prospects captured before leads carried the business become New leads, and their one-business group goes', function () {
    $user = groupLeadUser();
    $company = Company::create(['tenant_id' => $user->tenant_id, 'name' => 'Zanata Imóveis', 'website' => 'https://zanata.com.br', 'phone' => '5554999990000', 'industry' => 'Imobiliária']);
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Zanata Imóveis', 'status' => 'prospect', 'company_id' => $company->id, 'owner_user_id' => $user->id]);
    $search = App\Models\ProspectSearch::create([
        'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'query' => 'x', 'municipality_id' => 4314100,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => App\Enums\Prospecting\SearchStatus::Completed,
    ]);
    $prospect = App\Models\Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Zanata Imóveis', 'sources' => ['cnpj'],
        'cnpj' => '11222333000181', 'status' => App\Enums\Prospecting\ProspectStatus::Imported, 'crawl_status' => App\Enums\Prospecting\CrawlStatus::Done,
        'company_id' => $company->id, 'customer_id' => $customer->id, 'imported_at' => now()]);

    $groups = require database_path('migrations/2026_12_07_000100_create_crm_lead_groups.php');
    (fn () => $this->convertCompanies())->call($groups);
    expect(LeadGroup::where('company_id', $company->id)->exists())->toBeTrue();

    (require database_path('migrations/2026_12_07_000200_capture_leads_for_imported_prospects.php'))->up();

    $lead = Lead::where('customer_id', $customer->id)->sole();
    expect($lead->status->value)->toBe('new')
        ->and($lead->title)->toBe('Zanata Imóveis')
        ->and($lead->tax_id)->toBe('11222333000181')
        ->and($lead->website)->toBe('https://zanata.com.br')
        ->and($lead->industry)->toBe('Imobiliária')
        ->and($lead->source)->toBe('prospecting')
        ->and($lead->owner_user_id)->toBe($user->id)
        ->and($prospect->fresh()->lead_id)->toBe($lead->id)
        ->and(LeadGroup::where('company_id', $company->id)->exists())->toBeFalse();

    // Running it again changes nothing.
    (require database_path('migrations/2026_12_07_000200_capture_leads_for_imported_prospects.php'))->up();
    expect(Lead::where('customer_id', $customer->id)->count())->toBe(1);
});
