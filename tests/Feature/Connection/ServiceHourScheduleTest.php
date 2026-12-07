<?php

use App\Enums\Connection\Channel;
use App\Events\ConnectionUpdated;
use App\Models\Connection;
use App\Models\ServiceHourSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessHours;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Permission;

/**
 * Service hours as a workspace library: a schedule is written once in
 * Settings and connections follow it; hours typed on a connection land in the
 * library too.
 */
uses(RefreshDatabase::class);

beforeEach(fn () => Event::fake([ConnectionUpdated::class]));

function shsOwner(): User
{
    $user = User::factory()->create();
    $tenant = Tenant::create(['user_id' => $user->id]);
    $user->forceFill(['tenant_id' => $tenant->id])->save();
    $user->givePermissionTo(
        Permission::findOrCreate('service-hours.view', 'web'),
        Permission::findOrCreate('service-hours.update', 'web'),
    );

    return $user;
}

function shsConnection(User $owner, string $name, Channel $channel = Channel::WhatsappOfficial, ?array $hours = null): Connection
{
    return Connection::create([
        'tenant_id' => $owner->tenant_id,
        'channel' => $channel,
        'name' => $name,
        'color' => '#22c55e',
        'status' => 'active',
        'service_hours' => $hours,
    ]);
}

/** Mondays 09:00–18:00 in São Paulo. */
function shsWeek(string $awayMessage = 'Voltamos amanhã.'): array
{
    return [
        'timezone' => 'America/Sao_Paulo',
        'days' => [
            'mon' => [['open' => '09:00', 'close' => '18:00']],
            'tue' => [], 'wed' => [], 'thu' => [], 'fri' => [], 'sat' => [], 'sun' => [],
        ],
        'away_message' => $awayMessage,
    ];
}

$mondayAt10 = fn () => Carbon::parse('2026-07-20 10:00:00', 'America/Sao_Paulo');
$mondayAt20 = fn () => Carbon::parse('2026-07-20 20:00:00', 'America/Sao_Paulo');

test('a schedule created in Settings is applied to every connection picked', function () use ($mondayAt10, $mondayAt20) {
    $owner = shsOwner();
    $a = shsConnection($owner, 'WhatsApp');
    $b = shsConnection($owner, 'Instagram', Channel::Instagram);
    $untouched = shsConnection($owner, 'Telegram', Channel::Telegram);

    $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + [
            'name' => 'Comercial',
            'connection_ids' => [$a->id, $b->id],
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Comercial')
        ->assertJsonCount(2, 'data.connections');

    foreach ([$a, $b] as $connection) {
        $connection->refresh();
        expect($connection->service_hour_schedule_id)->not->toBeNull()
            ->and($connection->service_hours['enabled'])->toBeTrue()
            ->and(BusinessHours::isOpen($connection, $mondayAt10()))->toBeTrue()
            ->and(BusinessHours::isOpen($connection, $mondayAt20()))->toBeFalse()
            ->and(BusinessHours::awayMessage($connection))->toBe('Voltamos amanhã.');
    }

    expect($untouched->refresh()->service_hour_schedule_id)->toBeNull();
});

test('editing a schedule rewrites the hours on every connection that follows it', function () use ($mondayAt20) {
    $owner = shsOwner();
    $a = shsConnection($owner, 'A');
    $b = shsConnection($owner, 'B');

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'X', 'connection_ids' => [$a->id, $b->id]])
        ->json('data.id');

    $week = shsWeek('Fechado.');
    $week['days']['mon'] = [['open' => '09:00', 'close' => '22:00']];

    $this->putJson("/api/service-hour-schedules/{$id}", $week)->assertOk();

    foreach ([$a, $b] as $connection) {
        $connection->refresh();
        expect(BusinessHours::isOpen($connection, $mondayAt20()))->toBeTrue()
            ->and(BusinessHours::awayMessage($connection))->toBe('Fechado.');
    }
});

test('taking a connection off a schedule switches its hours off', function () {
    $owner = shsOwner();
    $a = shsConnection($owner, 'A');
    $b = shsConnection($owner, 'B');

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'X', 'connection_ids' => [$a->id, $b->id]])
        ->json('data.id');

    $this->putJson("/api/service-hour-schedules/{$id}", ['connection_ids' => [$a->id]])->assertOk();

    expect($b->refresh()->service_hour_schedule_id)->toBeNull()
        ->and($b->service_hours['enabled'])->toBeFalse()
        ->and($a->refresh()->service_hour_schedule_id)->toBe($id);
});

test('a schedule in use cannot be deleted', function () {
    $owner = shsOwner();
    $a = shsConnection($owner, 'Loja');

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'X', 'connection_ids' => [$a->id]])
        ->json('data.id');

    $this->deleteJson("/api/service-hour-schedules/{$id}")
        ->assertStatus(409)
        ->assertJsonPath('code', 'schedule_in_use');

    $this->putJson("/api/service-hour-schedules/{$id}", ['connection_ids' => []])->assertOk();
    $this->deleteJson("/api/service-hour-schedules/{$id}")->assertOk();

    expect(ServiceHourSchedule::count())->toBe(0);
});

test('hours typed on a connection are added to the library', function () {
    $owner = shsOwner();
    $connection = shsConnection($owner, 'Loja Centro');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/connections/{$connection->id}/service-hours", shsWeek() + ['enabled' => true, 'schedule_id' => null])
        ->assertOk()
        ->assertJsonPath('data.schedule.name', 'Loja Centro');

    $schedule = ServiceHourSchedule::sole();
    expect($schedule->tenant_id)->toBe($owner->tenant_id)
        ->and($connection->refresh()->service_hour_schedule_id)->toBe($schedule->id);
});

test('hours typed but left switched off do not fill the library', function () {
    $owner = shsOwner();
    $connection = shsConnection($owner, 'Loja');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/connections/{$connection->id}/service-hours", shsWeek() + ['enabled' => false, 'schedule_id' => null])
        ->assertOk();

    expect(ServiceHourSchedule::count())->toBe(0)
        ->and($connection->refresh()->service_hours['days']['mon'])->toHaveCount(1);
});

test('a connection picks an existing schedule without retyping the week', function () use ($mondayAt10) {
    $owner = shsOwner();
    $first = shsConnection($owner, 'Primeira');
    $second = shsConnection($owner, 'Segunda');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/connections/{$first->id}/service-hours", shsWeek() + ['enabled' => true, 'schedule_id' => null])
        ->assertOk();
    $scheduleId = $first->refresh()->service_hour_schedule_id;

    $this->putJson("/api/connections/{$second->id}/service-hours", ['enabled' => true, 'schedule_id' => $scheduleId])
        ->assertOk()
        ->assertJsonPath('data.schedule_id', $scheduleId)
        ->assertJsonPath('data.schedule.other_connections.0.name', 'Primeira');

    expect(BusinessHours::isOpen($second->refresh(), $mondayAt10()))->toBeTrue()
        ->and(ServiceHourSchedule::count())->toBe(1);
});

test('editing the week from a connection edits the shared schedule', function () use ($mondayAt20) {
    $owner = shsOwner();
    $first = shsConnection($owner, 'Primeira');
    $second = shsConnection($owner, 'Segunda');

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'X', 'connection_ids' => [$first->id, $second->id]])
        ->json('data.id');

    $week = shsWeek();
    $week['days']['mon'] = [['open' => '09:00', 'close' => '22:00']];

    $this->putJson("/api/connections/{$first->id}/service-hours", $week + ['enabled' => true, 'schedule_id' => $id])
        ->assertOk();

    expect(BusinessHours::isOpen($second->refresh(), $mondayAt20()))->toBeTrue();
});

test('a connection can split off with hours of its own', function () use ($mondayAt20) {
    $owner = shsOwner();
    $first = shsConnection($owner, 'Primeira');
    $second = shsConnection($owner, 'Segunda');

    $id = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'X', 'connection_ids' => [$first->id, $second->id]])
        ->json('data.id');

    $week = shsWeek();
    $week['days']['mon'] = [['open' => '09:00', 'close' => '22:00']];

    $this->putJson("/api/connections/{$first->id}/service-hours", $week + [
        'enabled' => true,
        'schedule_id' => null,
        'schedule_name' => 'Plantão',
    ])->assertOk()->assertJsonPath('data.schedule.name', 'Plantão');

    expect($first->refresh()->service_hour_schedule_id)->not->toBe($id)
        ->and(BusinessHours::isOpen($first, $mondayAt20()))->toBeTrue()
        ->and(BusinessHours::isOpen($second->refresh(), $mondayAt20()))->toBeFalse();
});

test('a schedule from another workspace cannot be picked or edited', function () {
    $owner = shsOwner();
    $stranger = shsOwner();
    $theirs = ServiceHourSchedule::create(['tenant_id' => $stranger->tenant_id, 'name' => 'Deles'] + shsWeek());
    $connection = shsConnection($owner, 'Minha');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/connections/{$connection->id}/service-hours", ['enabled' => true, 'schedule_id' => $theirs->id])
        ->assertUnprocessable();

    $this->putJson("/api/service-hour-schedules/{$theirs->id}", ['name' => 'Nosso'])->assertNotFound();
    $this->deleteJson("/api/service-hour-schedules/{$theirs->id}")->assertNotFound();

    $this->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'Y', 'connection_ids' => [shsConnection($stranger, 'Deles')->id]])
        ->assertUnprocessable();
});

test('names stay unique within the workspace', function () {
    $owner = shsOwner();

    $this->actingAs($owner, 'sanctum')->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'Comercial'])->assertCreated();
    $this->postJson('/api/service-hour-schedules', shsWeek() + ['name' => 'comercial'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'comercial (2)');
});

test('the migration groups identical schedules into one library entry', function () {
    $owner = shsOwner();
    $hours = shsWeek() + ['enabled' => true];
    $a = shsConnection($owner, 'A', hours: $hours);
    $b = shsConnection($owner, 'B', hours: $hours);
    $c = shsConnection($owner, 'C', hours: array_merge($hours, ['timezone' => 'UTC']));
    $off = shsConnection($owner, 'Off', hours: array_merge($hours, ['enabled' => false]));

    $migration = require database_path('migrations/2026_12_07_000100_create_service_hour_schedules_table.php');
    $migration->down();
    $migration->up();

    expect(ServiceHourSchedule::count())->toBe(2)
        ->and(ServiceHourSchedule::where('name', 'A +1')->exists())->toBeTrue();

    $shared = ServiceHourSchedule::where('name', 'A +1')->sole();
    expect(Connection::whereIn('id', [$a->id, $b->id])->pluck('service_hour_schedule_id')->unique()->all())->toBe([$shared->id])
        ->and($c->refresh()->service_hour_schedule_id)->not->toBe($shared->id)
        ->and($off->refresh()->service_hour_schedule_id)->toBeNull();
});

