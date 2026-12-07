<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Service hours become a workspace library: a schedule is written once in
     * Settings and picked by every connection that keeps those hours. A
     * workspace with six channels on the same 08:00–18:00 used to type the
     * same week six times, and change it six times.
     *
     * `connections.service_hours` stays the copy every reader uses at runtime
     * (BusinessHours, statistics, insights, reservations, the flow test panel).
     * Saving a schedule rewrites the copy on each connection linked to it —
     * see App\Services\ServiceHours\ServiceHourSchedules.
     *
     * Backfill: every connection whose service hours are switched on gets a
     * schedule, and connections in one workspace with an identical week,
     * timezone and away message share one, which is the point of the change.
     * Schedules that are switched off are left as an unlinked copy: nobody
     * chose to keep those hours, and listing them would fill the library with
     * the default week the form offers.
     */
    public function up(): void
    {
        Schema::create('service_hour_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('timezone', 64);
            // { "mon": [{ "open": "08:00", "close": "18:00" }], ... }
            $table->json('days');
            $table->text('away_message')->nullable();
            $table->timestamps();
        });

        Schema::table('connections', function (Blueprint $table) {
            $table->foreignId('service_hour_schedule_id')
                ->nullable()
                ->after('service_hours')
                ->constrained('service_hour_schedules')
                ->nullOnDelete();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_hour_schedule_id');
        });

        Schema::dropIfExists('service_hour_schedules');
    }

    private function backfill(): void
    {
        $days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

        /** @var array<string, array{tenant_id:int, config:array, connections: array<int, array{id:int, name:string}>}> $groups */
        $groups = [];

        DB::table('connections')
            ->whereNotNull('service_hours')
            ->where('channel', '!=', 'email')
            ->orderBy('id')
            ->select(['id', 'tenant_id', 'name', 'service_hours'])
            ->chunk(500, function ($rows) use (&$groups, $days) {
                foreach ($rows as $row) {
                    $config = json_decode((string) $row->service_hours, true);

                    if (! is_array($config) || empty($config['enabled']) || empty($config['timezone'])) {
                        continue;
                    }

                    $week = [];
                    foreach ($days as $day) {
                        $week[$day] = array_values(array_map(
                            fn ($range) => ['open' => (string) ($range['open'] ?? ''), 'close' => (string) ($range['close'] ?? '')],
                            is_array($config['days'][$day] ?? null) ? $config['days'][$day] : [],
                        ));
                    }

                    $away = trim((string) ($config['away_message'] ?? ''));
                    $key = $row->tenant_id.'|'.md5(json_encode([$config['timezone'], $week, $away]));

                    $groups[$key] ??= [
                        'tenant_id' => (int) $row->tenant_id,
                        'config' => ['timezone' => $config['timezone'], 'days' => $week, 'away_message' => $away],
                        'connections' => [],
                    ];
                    $groups[$key]['connections'][] = ['id' => (int) $row->id, 'name' => (string) $row->name];
                }
            });

        foreach ($groups as $group) {
            $first = $group['connections'][0]['name'] ?: 'Horário';
            $others = count($group['connections']) - 1;
            $name = mb_substr($others > 0 ? "{$first} +{$others}" : $first, 0, 100);

            $scheduleId = DB::table('service_hour_schedules')->insertGetId([
                'tenant_id' => $group['tenant_id'],
                'name' => $name,
                'timezone' => $group['config']['timezone'],
                'days' => json_encode($group['config']['days']),
                'away_message' => $group['config']['away_message'] !== '' ? $group['config']['away_message'] : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Query builder on purpose: `updated_at` is not touched, nothing on
            // these connections changed except the link.
            DB::table('connections')
                ->whereIn('id', array_column($group['connections'], 'id'))
                ->update(['service_hour_schedule_id' => $scheduleId]);
        }
    }
};
