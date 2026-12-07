<?php

namespace App\Http\Controllers\Api;

use App\Enums\Connection\Channel;
use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\ServiceHourSchedule;
use App\Services\BusinessHours;
use App\Services\ServiceHours\ServiceHourSchedules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Settings → Service hours: the workspace's library of weekly schedules.
 * A connection picks one instead of typing its week again; see
 * App\Services\ServiceHours\ServiceHourSchedules for how the copies stay
 * in step.
 */
class ServiceHourScheduleController extends Controller
{
    public function __construct(private ServiceHourSchedules $schedules)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $schedules = $tenant->serviceHourSchedules()
            ->with(['connections' => fn ($q) => $q->orderBy('name')->select(['id', 'name', 'channel', 'service_hour_schedule_id', 'service_hours'])])
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $schedules->map(fn (ServiceHourSchedule $schedule) => $this->present($schedule))->values(),
            // What a new schedule starts from: the workspace's own clock.
            'defaults' => BusinessHours::defaultConfig($tenant),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $validated = $request->validate($this->rules($request));

        $schedule = DB::transaction(function () use ($tenant, $validated) {
            $schedule = $this->schedules->create($tenant, $validated['name'], $validated);

            if (array_key_exists('connection_ids', $validated)) {
                $this->schedules->syncConnections($schedule, $validated['connection_ids'] ?? []);
            }

            return $schedule;
        });

        return response()->json(['data' => $this->present($schedule->fresh('connections'))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $schedule = $tenant->serviceHourSchedules()->findOrFail($id);
        $validated = $request->validate($this->rules($request, 'sometimes'));

        if (array_key_exists('name', $validated)) {
            $validated['name'] = $this->schedules->uniqueName($tenant, $validated['name'], $schedule->id);
        }

        DB::transaction(function () use ($schedule, $validated) {
            $this->schedules->update($schedule, $validated);

            if (array_key_exists('connection_ids', $validated)) {
                $this->schedules->syncConnections($schedule, $validated['connection_ids'] ?? []);
            }
        });

        return response()->json(['data' => $this->present($schedule->fresh('connections'))]);
    }

    /**
     * Refused while a connection follows it: deleting would leave those
     * connections gated by hours nobody can see or edit any more. Take them
     * off the schedule first (or move them to another one).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $schedule = $request->user()->tenant->serviceHourSchedules()->findOrFail($id);

        $inUse = $schedule->connections()->orderBy('name')->pluck('name');
        if ($inUse->isNotEmpty()) {
            return response()->json([
                'message' => 'These hours are still used by: '.$inUse->implode(', ').'. Remove them from those connections first.',
                'code' => 'schedule_in_use',
                'connections' => $inUse->values(),
            ], 409);
        }

        $schedule->delete();

        return response()->json(['message' => 'Deleted']);
    }

    private function rules(Request $request, string $presence = 'required'): array
    {
        $tenantId = $request->user()->tenant_id;

        return [
            'name' => [$presence, 'string', 'max:100'],
            'connection_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'connection_ids.*' => [
                'integer',
                Rule::exists('connections', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where(fn ($q) => $q->where('channel', '!=', Channel::Email->value)),
            ],
        ] + ServiceHourSchedules::fieldRules($presence);
    }

    private function present(ServiceHourSchedule $schedule): array
    {
        return [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'timezone' => $schedule->timezone,
            'days' => ServiceHourSchedules::normalizeDays($schedule->days ?? []),
            'away_message' => (string) ($schedule->away_message ?? ''),
            'connections' => $schedule->connections->map(fn (Connection $connection) => [
                'id' => $connection->id,
                'name' => $connection->name,
                'channel' => $connection->channel?->value,
                'enabled' => (bool) ($connection->service_hours['enabled'] ?? false),
            ])->values(),
            'updated_at' => $schedule->updated_at?->toIso8601String(),
        ];
    }
}
