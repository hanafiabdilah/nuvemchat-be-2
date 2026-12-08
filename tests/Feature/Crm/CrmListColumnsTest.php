<?php

use App\Events\CrmChanged;
use App\Events\CrmNotice;
use App\Models\CrmCustomField;
use App\Models\CrmTask;
use App\Models\Customer;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\CrmFixtures;

/*
 * The CRM lists people shape themselves: up to five columns of their choice
 * besides the name, phone and e-mail fields that open a conversation inside
 * Pingly, and the next open task on every row.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([CrmNotice::class, CrmChanged::class]);
});

test('each person keeps their own columns per list, at most five', function () {
    $ana = CrmFixtures::user(CrmFixtures::SALES);
    $budi = CrmFixtures::user(CrmFixtures::SALES, $ana->tenant, 'Budi');

    $this->actingAs($ana)->getJson('/api/user')->assertOk()
        ->assertJsonPath('list_columns.leads', null)
        ->assertJsonPath('list_columns.contacts', null);

    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'leads', 'columns' => ['email', 'phone', 'cf:tipo']])
        ->assertOk()
        ->assertJsonPath('list_columns.leads', ['email', 'phone', 'cf:tipo'])
        ->assertJsonPath('list_columns.contacts', null);

    // Somebody else's list is untouched.
    expect($budi->fresh()->listColumnSettings()['leads'])->toBeNull();

    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'leads', 'columns' => ['a', 'b', 'c', 'd', 'e', 'f']])
        ->assertStatus(422)->assertJsonValidationErrors('columns');
    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'deals', 'columns' => []])
        ->assertStatus(422)->assertJsonValidationErrors('list');
    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'leads', 'columns' => ['email', 'email']])
        ->assertStatus(422);

    // Only the name is a choice too; null goes back to the default.
    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'contacts', 'columns' => []])
        ->assertOk()->assertJsonPath('list_columns.contacts', []);
    $this->actingAs($ana)->putJson('/api/user/list-columns', ['list' => 'leads', 'columns' => null])
        ->assertOk()->assertJsonPath('list_columns.leads', null);
});

test('phone and e-mail fields store a number to write to and an address', function () {
    $user = CrmFixtures::user(CrmFixtures::ALL);
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Lina', 'status' => 'new']);

    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'WhatsApp', 'type' => 'phone'])->assertCreated();
    $this->actingAs($user)->postJson('/api/crm/custom-fields', ['entity' => 'customer', 'label' => 'E-mail financeiro', 'type' => 'email'])->assertCreated();

    // A Brazilian number typed the national way gets the country code.
    $this->actingAs($user)->putJson("/api/customers/{$customer->id}", ['custom_fields' => [
        'whatsapp' => '(11) 98765-4321',
        'e_mail_financeiro' => ' Financeiro@Loja.example ',
    ]])->assertOk()
        ->assertJsonPath('data.custom_fields.whatsapp', '5511987654321')
        ->assertJsonPath('data.custom_fields.e_mail_financeiro', 'financeiro@loja.example');

    $this->actingAs($user)->putJson("/api/customers/{$customer->id}", ['custom_fields' => ['whatsapp' => '12']])
        ->assertStatus(422)->assertJsonValidationErrors('custom_fields.whatsapp');
    $this->actingAs($user)->putJson("/api/customers/{$customer->id}", ['custom_fields' => ['e_mail_financeiro' => 'not an address']])
        ->assertStatus(422)->assertJsonValidationErrors('custom_fields.e_mail_financeiro');
});

test('a text field may become a phone or an e-mail, and nothing else changes type', function () {
    $user = CrmFixtures::user(CrmFixtures::ALL);
    $text = CrmCustomField::create(['tenant_id' => $user->tenant_id, 'entity' => 'customer', 'key' => 'whatsapp', 'label' => 'WhatsApp', 'type' => 'text']);
    $choice = CrmCustomField::create(['tenant_id' => $user->tenant_id, 'entity' => 'customer', 'key' => 'tipo', 'label' => 'Tipo', 'type' => 'select', 'options' => ['MEI', 'ME']]);
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Lina', 'status' => 'new', 'custom_fields' => ['whatsapp' => '(11) 98765-4321', 'tipo' => 'MEI']]);
    $unclear = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Budi', 'status' => 'new', 'custom_fields' => ['whatsapp' => 'ligar de manhã']]);
    $before = $customer->fresh()->updated_at;

    $this->actingAs($user)->putJson("/api/crm/custom-fields/{$text->id}", ['type' => 'phone'])
        ->assertOk()->assertJsonPath('data.type', 'phone');

    // A number typed the national way gets the workspace's country code —
    // otherwise "(11) 9…" reads as a number in another country. Anything
    // that is not a number stays as it was typed, and the rest is untouched.
    expect($customer->fresh()->custom_fields)->toBe(['whatsapp' => '5511987654321', 'tipo' => 'MEI'])
        ->and($customer->fresh()->updated_at->equalTo($before))->toBeTrue()
        ->and($unclear->fresh()->custom_fields['whatsapp'])->toBe('ligar de manhã');

    $this->actingAs($user)->putJson("/api/crm/custom-fields/{$text->id}", ['type' => 'text'])
        ->assertStatus(422)->assertJsonValidationErrors('type');
    $this->actingAs($user)->putJson("/api/crm/custom-fields/{$choice->id}", ['type' => 'phone'])
        ->assertStatus(422)->assertJsonValidationErrors('type');
    // Keeping the same type is not a change.
    $this->actingAs($user)->putJson("/api/crm/custom-fields/{$choice->id}", ['type' => 'select', 'label' => 'Tipo de empresa'])
        ->assertOk()->assertJsonPath('data.label', 'Tipo de empresa');
});

test('the lead list carries the next open task and the customer details for its columns', function () {
    $user = CrmFixtures::user(CrmFixtures::SALES);
    $customer = Customer::create([
        'tenant_id' => $user->tenant_id, 'name' => 'Rina', 'status' => 'prospect',
        'email' => 'rina@studio.example', 'phone' => '5511900000001', 'custom_fields' => ['tipo' => 'MEI'],
    ]);
    $lead = Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $customer->id, 'title' => 'Studio Aurora', 'status' => 'new', 'email' => 'contato@studio.example']);
    $quiet = Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $customer->id, 'title' => 'Sem tarefa', 'status' => 'new']);

    $task = fn (array $extra) => CrmTask::create($extra + ['tenant_id' => $user->tenant_id, 'subject_type' => 'lead', 'subject_id' => $lead->id, 'customer_id' => $customer->id]);
    $task(['title' => 'Feita', 'due_at' => now()->subDays(3), 'completed_at' => now()]);
    $task(['title' => 'Sem data']);
    $task(['title' => 'Ligar depois', 'due_at' => now()->addDays(3)]);
    $task(['title' => 'Enviar proposta', 'due_at' => now()->addHour()]);

    $rows = collect($this->actingAs($user)->getJson('/api/leads')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$lead->id]['next_task']['title'])->toBe('Enviar proposta')
        ->and($rows[$lead->id]['next_task']['overdue'])->toBeFalse()
        ->and($rows[$quiet->id]['next_task'])->toBeNull()
        ->and($rows[$lead->id]['customer']['email'])->toBe('rina@studio.example')
        ->and($rows[$lead->id]['customer']['phone'])->toBe('5511900000001')
        ->and($rows[$lead->id]['customer']['custom_fields']['tipo'])->toBe('MEI');
});

test('the contact list carries the next open task about each person', function () {
    $user = CrmFixtures::user(CrmFixtures::SALES);
    $rina = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Rina', 'status' => 'new']);
    $budi = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Budi', 'status' => 'new']);

    CrmTask::create(['tenant_id' => $user->tenant_id, 'title' => 'Atrasada', 'subject_type' => 'customer', 'subject_id' => $rina->id, 'customer_id' => $rina->id, 'due_at' => now()->subDay()]);

    $rows = collect($this->actingAs($user)->getJson('/api/customers')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$rina->id]['next_task']['title'])->toBe('Atrasada')
        ->and($rows[$rina->id]['next_task']['overdue'])->toBeTrue()
        ->and($rows[$budi->id]['next_task'])->toBeNull();
});
