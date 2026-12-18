<?php

use App\Events\CrmChanged;
use App\Events\CrmNotice;
use App\Models\Customer;
use App\Models\Lead;
use App\Services\Crm\CrmTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\CrmFixtures;

/*
 * "Last contact": when a lead was last marked Contacted, written by itself.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([CrmChanged::class, CrmNotice::class]);
});

function contactedUser(?\App\Models\Tenant $tenant = null): App\Models\User
{
    return CrmFixtures::user([...CrmFixtures::ALL, ...CrmFixtures::SALES_ADMIN, ...CrmFixtures::INSIGHTS], $tenant);
}

function contactedLead($test, App\Models\User $user, array $data = []): int
{
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);

    return $test->actingAs($user)->postJson('/api/leads', ['title' => 'Padaria', 'customer_id' => $customer->id, ...$data])
        ->assertCreated()->json('data.id');
}

test('marking a lead Contacted writes the moment, and moving on keeps it', function () {
    $user = contactedUser();
    $id = contactedLead($this, $user);

    expect(Lead::find($id)->contacted_at)->toBeNull();

    Carbon::setTestNow('2026-12-10 14:30:00');
    $this->actingAs($user)->putJson("/api/leads/{$id}", ['status' => 'contacted'])
        ->assertOk()->assertJsonPath('data.contacted_at', '2026-12-10T14:30:00+00:00');

    // Editing something else, or saving the same status, leaves it alone.
    Carbon::setTestNow('2026-12-11 09:00:00');
    $this->actingAs($user)->putJson("/api/leads/{$id}", ['status' => 'contacted', 'title' => 'Padaria Central'])->assertOk();
    $this->actingAs($user)->putJson("/api/leads/{$id}", ['status' => 'qualified'])->assertOk();
    expect(Lead::find($id)->contacted_at->toDateTimeString())->toBe('2026-12-10 14:30:00');

    // Marked again: the date moves.
    Carbon::setTestNow('2026-12-15 16:00:00');
    $this->actingAs($user)->putJson("/api/leads/{$id}", ['status' => 'contacted'])->assertOk();
    expect(Lead::find($id)->contacted_at->toDateTimeString())->toBe('2026-12-15 16:00:00');
});

test('a lead created as Contacted, or marked in bulk, gets the date too', function () {
    $user = contactedUser();
    Carbon::setTestNow('2026-12-12 10:00:00');

    $created = contactedLead($this, $user, ['status' => 'contacted']);
    $other = contactedLead($this, $user);

    $this->actingAs($user)->postJson('/api/leads/bulk', ['action' => 'set_status', 'value' => 'contacted', 'ids' => [$other]])->assertOk();

    expect(Lead::find($created)->contacted_at?->toDateTimeString())->toBe('2026-12-12 10:00:00')
        ->and(Lead::find($other)->contacted_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
});

test('an import that says "contacted" does not invent when', function () {
    $user = contactedUser();
    $csv = "Empresa,Status\nPadaria Sul,Contatado\n";

    $preview = $this->actingAs($user)->post('/api/leads/import/preview', [
        'file' => UploadedFile::fake()->createWithContent('leads.csv', $csv),
    ])->assertOk()->json();

    $this->actingAs($user)->postJson('/api/leads/import', ['token' => $preview['token'], 'mapping' => $preview['mapping'], 'on_match' => 'fill'])
        ->assertOk();

    $lead = Lead::firstWhere('title', 'Padaria Sul');
    expect($lead->status->value)->toBe('contacted')->and($lead->contacted_at)->toBeNull();
});

test('older leads are filled from their timeline, once', function () {
    $user = contactedUser();
    $id = contactedLead($this, $user);
    $lead = Lead::find($id);

    foreach (['2026-11-01 08:00:00' => 'contacted', '2026-11-03 08:00:00' => 'new', '2026-11-05 11:15:00' => 'contacted'] as $at => $to) {
        CrmTimeline::record($lead, CrmTimeline::LEAD_STATUS_CHANGED, $user, ['entity' => 'lead', 'to' => $to], occurredAt: Carbon::parse($at));
    }
    $untouched = contactedLead($this, $user);

    $this->artisan('crm:backfill-lead-contacted-at', ['--dry-run' => true])->expectsOutputToContain('Would fill 1 leads.')->assertSuccessful();
    expect(Lead::find($id)->contacted_at)->toBeNull();

    $this->artisan('crm:backfill-lead-contacted-at')->expectsOutputToContain('Filled 1 leads.')->assertSuccessful();
    expect(Lead::find($id)->contacted_at->toDateTimeString())->toBe('2026-11-05 11:15:00')
        ->and(Lead::find($untouched)->contacted_at)->toBeNull();

    $this->artisan('crm:backfill-lead-contacted-at')->expectsOutputToContain('Filled 0 leads.')->assertSuccessful();
    expect(DB::table('crm_leads')->whereNotNull('contacted_at')->count())->toBe(1);
});

test('the list orders by a clicked column, with empty values last either way', function () {
    $user = contactedUser();
    $colleague = CrmFixtures::user(CrmFixtures::SALES, $user->tenant, 'Bruno');
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Marta', 'status' => 'new']);
    $make = fn (string $title, array $extra) => Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $customer->id, 'title' => $title, 'status' => 'new', ...$extra])->id;

    $early = $make('Beta', ['contacted_at' => '2026-12-01 10:00:00', 'value_cents' => 5000, 'score' => 40, 'owner_user_id' => $colleague->id]);
    $late = $make('Alfa', ['contacted_at' => '2026-12-09 10:00:00', 'value_cents' => 900, 'score' => 80, 'owner_user_id' => $user->id]);
    $never = $make('Gama', ['score' => 10]);

    $ids = fn (array $query) => $this->actingAs($user)->getJson('/api/leads?'.http_build_query($query))->assertOk()->json('data.*.id');

    expect($ids([]))->toBe([$never, $late, $early])
        ->and($ids(['sort' => 'contacted', 'direction' => 'desc']))->toBe([$late, $early, $never])
        ->and($ids(['sort' => 'contacted', 'direction' => 'asc']))->toBe([$early, $late, $never])
        ->and($ids(['sort' => 'title', 'direction' => 'asc']))->toBe([$late, $early, $never])
        ->and($ids(['sort' => 'value', 'direction' => 'desc']))->toBe([$early, $late, $never])
        ->and($ids(['sort' => 'value', 'direction' => 'asc']))->toBe([$late, $early, $never])
        ->and($ids(['sort' => 'score', 'direction' => 'desc']))->toBe([$late, $early, $never])
        ->and($ids(['sort' => 'created', 'direction' => 'asc']))->toBe([$early, $late, $never])
        // Ana before Bruno; nobody in charge last.
        ->and($ids(['sort' => 'owner', 'direction' => 'asc']))->toBe([$late, $early, $never])
        ->and($ids(['sort' => 'owner', 'direction' => 'desc']))->toBe([$early, $late, $never]);

    $this->actingAs($user)->getJson('/api/leads?sort=custom_fields')->assertJsonValidationErrors('sort');
});
