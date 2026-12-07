<?php

use App\Models\Admin;
use App\Models\ProspectSearch;
use App\Models\Setting;
use App\Services\Prospecting\CnpjaUsage;
use App\Services\Prospecting\ProspectingConfig;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\CrmFixtures;

/*
 * The CNPJá quota the prospecting searches spend. CNPJá's API does not expose
 * it, so the Back Office rebuilds it from what each search recorded and warns
 * on the Health page before CNPJá starts refusing searches (402).
 */

uses(RefreshDatabase::class);

function cnpjaUsageAdmin(array $permissions): Admin
{
    $role = Role::findOrCreate('cnpja-usage-'.implode('-', $permissions), 'web');
    $role->forceFill(['is_platform' => true])->save();

    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $admin = Admin::factory()->create();
    $admin->assignRole($role);
    $admin->forceFill(['two_factor_secret' => 'ABCDEFGHIJKLMNOP', 'two_factor_confirmed_at' => now()])->save();

    return $admin;
}

/** A search that ran at `$startedAt` and recorded these CNPJá stats. */
function cnpjaUsageSearch(int $tenantId, int $userId, string $startedAt, array $stats): ProspectSearch
{
    return ProspectSearch::create([
        'tenant_id' => $tenantId, 'user_id' => $userId, 'query' => 'x', 'municipality_id' => 4314100,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 100, 'status' => 'completed',
        'stats' => $stats, 'filters' => [], 'cnaes' => [], 'categories' => [],
        'started_at' => CarbonImmutable::parse($startedAt, 'America/Sao_Paulo'),
    ]);
}

test('the usage period runs from one renewal day to the next, on Brazil\'s calendar', function () {
    Setting::set(ProspectingConfig::KEY_CNPJA_RENEWAL_DAY, '15');

    [$start, $end] = CnpjaUsage::period(CarbonImmutable::parse('2026-12-07 10:00', 'America/Sao_Paulo'));
    expect($start->format('Y-m-d H:i'))->toBe('2026-11-15 00:00')
        ->and($end->format('Y-m-d H:i'))->toBe('2026-12-15 00:00');

    [$start] = CnpjaUsage::period(CarbonImmutable::parse('2026-12-15 00:00', 'America/Sao_Paulo'));
    expect($start->format('Y-m-d'))->toBe('2026-12-15');

    // 02:00 UTC on the 1st is still the 30th in Brazil: last period.
    Setting::set(ProspectingConfig::KEY_CNPJA_RENEWAL_DAY, '1');
    [$start] = CnpjaUsage::period(CarbonImmutable::parse('2026-12-01 02:00', 'UTC'));
    expect($start->format('Y-m-d'))->toBe('2026-11-01');

    // A renewal on the 31st has no day in most months: clamped to 28.
    Setting::set(ProspectingConfig::KEY_CNPJA_RENEWAL_DAY, '31');
    expect(ProspectingConfig::cnpjaRenewalDay())->toBe(28);
});

test('the usage adds up this period\'s billed queries, oldest searches by their records', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'America/Sao_Paulo'));
    Setting::set(ProspectingConfig::KEY_CNPJA_MONTHLY_QUOTA, '1000');
    $a = CrmFixtures::user([]);
    $b = CrmFixtures::user([]);

    cnpjaUsageSearch($a->tenant_id, $a->id, '2026-12-02 09:00', ['cnpj_records' => 300, 'cnpj_queries' => 300, 'cnpj_places' => 120, 'cnpj_businesses' => 100]);
    cnpjaUsageSearch($a->tenant_id, $a->id, '2026-12-03 09:00', ['cnpj_records' => 0, 'cnpj_queries' => 1]);
    // From before `cnpj_queries` existed: counted by its records.
    cnpjaUsageSearch($b->tenant_id, $b->id, '2026-12-04 09:00', ['cnpj_records' => 100, 'cnpj_places' => 100]);
    // Map-only search: spent nothing.
    cnpjaUsageSearch($b->tenant_id, $b->id, '2026-12-05 09:00', ['overture_places' => 40]);
    // Last period: not this quota's.
    cnpjaUsageSearch($b->tenant_id, $b->id, '2026-11-30 23:00', ['cnpj_queries' => 900]);

    $usage = app(CnpjaUsage::class)->summary();

    expect($usage['used'])->toBe(401)
        ->and($usage['remaining'])->toBe(599)
        ->and($usage['pct'])->toBe(40.1)
        ->and($usage['searches'])->toBe(4)
        ->and($usage['records'])->toBe(400)
        ->and($usage['places'])->toBe(220)
        ->and($usage['businesses'])->toBe(100)
        ->and($usage['tenants'][0])->toMatchArray(['tenant_id' => $a->tenant_id, 'searches' => 2, 'queries' => 301])
        ->and($usage['tenants'][1])->toMatchArray(['tenant_id' => $b->tenant_id, 'searches' => 2, 'queries' => 100]);
});

test('Integrations sets the quota and renewal day, the dashboard reads the usage', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'America/Sao_Paulo'));
    $admin = cnpjaUsageAdmin(['bo.settings.manage']);
    $viewer = cnpjaUsageAdmin(['bo.prospecting.view']);
    $user = CrmFixtures::user([]);
    cnpjaUsageSearch($user->tenant_id, $user->id, '2026-12-06 09:00', ['cnpj_queries' => 220]);
    // Before the 5th: last period once the renewal day moves.
    cnpjaUsageSearch($user->tenant_id, $user->id, '2026-12-02 09:00', ['cnpj_queries' => 70]);

    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings', [
        'prospecting' => ['cnpja_monthly_quota' => 60000, 'cnpja_renewal_day' => 5],
    ])->assertOk();

    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/settings')
        ->assertJsonPath('data.prospecting.cnpja_monthly_quota', 60000)
        ->assertJsonPath('data.prospecting.cnpja_renewal_day', 5);

    $this->actingAs($viewer, 'sanctum')->getJson('/api/admin/prospecting/usage')
        ->assertOk()
        ->assertJsonPath('data.quota', 60000)
        ->assertJsonPath('data.used', 220)
        ->assertJsonPath('data.renewal_day', 5);

    $this->actingAs($admin, 'sanctum')->putJson('/api/admin/settings', [
        'prospecting' => ['cnpja_renewal_day' => 31],
    ])->assertStatus(422);

    // Two different jobs: setting the plan's numbers is not reading the usage,
    // and reading the usage does not hand out the settings page.
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/prospecting/usage')->assertForbidden();
    $this->actingAs($viewer, 'sanctum')->putJson('/api/admin/settings', [
        'prospecting' => ['cnpja_renewal_day' => 3],
    ])->assertForbidden();
});

test('the Health page warns before the quota runs out, and is quiet when prospecting is off', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'America/Sao_Paulo'));
    $admin = cnpjaUsageAdmin(['bo.health.view']);
    $user = CrmFixtures::user([]);
    $check = fn () => collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/health')->json('data.checks'))
        ->firstWhere('key', 'prospecting:cnpja-quota');

    expect($check()['status'])->toBe('ok')->and($check()['value'])->toBe('Off');

    config(['prospecting.enabled' => true]);
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'cnpja-key');
    Setting::set(ProspectingConfig::KEY_CNPJA_MONTHLY_QUOTA, '1000');

    $search = cnpjaUsageSearch($user->tenant_id, $user->id, '2026-12-02 09:00', ['cnpj_queries' => 500]);
    expect($check()['status'])->toBe('ok')->and($check()['value'])->toBe('500 / 1.000');

    $search->update(['stats' => ['cnpj_queries' => 850]]);
    expect($check()['status'])->toBe('warn');

    $search->update(['stats' => ['cnpj_queries' => 1000]]);
    expect($check()['status'])->toBe('down')
        ->and($check()['meta']['rows'][0])->toMatchArray(['tenant_id' => $user->tenant_id, 'queries' => 1000]);
});
