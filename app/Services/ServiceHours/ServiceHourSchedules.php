<?php

namespace App\Services\ServiceHours;

use App\Enums\Connection\Channel;
use App\Events\ConnectionUpdated;
use App\Models\Connection;
use App\Models\ServiceHourSchedule;
use App\Models\Tenant;
use App\Services\BusinessHours;
use Illuminate\Support\Facades\DB;

/**
 * The one place that writes a service-hours schedule and the connections that
 * follow it.
 *
 * ⚠️ Two copies of the same week, on purpose. The schedule in the library is
 * what people edit; `connections.service_hours` is what runtime reads
 * (BusinessHours, statistics, insights, reservations, the flow test panel —
 * a dozen readers that each take a Connection). Moving every reader to the
 * schedule would be a wide change for no behaviour gained, so the copy stays
 * and this class keeps it in step: every write to a schedule rewrites the copy
 * on each connection linked to it, inside the same transaction.
 *
 * What belongs to the schedule: timezone, the week, the away message.
 * What stays on the connection: `enabled` and `human_availability` — whether
 * this channel is gated by hours at all is a choice about the channel, not
 * about the hours.
 *
 * Deleting a schedule is refused while a connection uses it (the controller
 * says so), so a schedule never disappears from under a connection that
 * relies on it.
 */
class ServiceHourSchedules
{
    /** Canonical week: every day key, in order, each a list of {open, close}. */
    public static function normalizeDays(array $days): array
    {
        $week = [];
        foreach (BusinessHours::DAYS as $day) {
            $week[$day] = array_values(array_map(
                fn ($range) => ['open' => (string) ($range['open'] ?? ''), 'close' => (string) ($range['close'] ?? '')],
                is_array($days[$day] ?? null) ? $days[$day] : [],
            ));
        }

        return $week;
    }

    /** Validation rules for the schedule's own fields (shared by both endpoints). */
    public static function fieldRules(string $presence = 'required'): array
    {
        return [
            'timezone' => [$presence, 'string', \Illuminate\Validation\Rule::in(timezone_identifiers_list())],
            'away_message' => ['nullable', 'string', 'max:1000'],
            'days' => [$presence, 'array'],
            'days.*' => ['array', 'max:10'],
            'days.*.*.open' => ['required', 'date_format:H:i'],
            'days.*.*.close' => ['required', 'date_format:H:i'],
        ];
    }

    public function create(Tenant $tenant, string $name, array $fields): ServiceHourSchedule
    {
        return ServiceHourSchedule::create([
            'tenant_id' => $tenant->id,
            'name' => $this->uniqueName($tenant, $name),
            'timezone' => $fields['timezone'],
            'days' => self::normalizeDays($fields['days'] ?? []),
            'away_message' => $this->awayMessage($fields['away_message'] ?? null),
        ]);
    }

    /**
     * Change a schedule and every connection that follows it. `$fields` may
     * carry any of name / timezone / days / away_message.
     */
    public function update(ServiceHourSchedule $schedule, array $fields): ServiceHourSchedule
    {
        DB::transaction(function () use ($schedule, $fields) {
            $changes = [];

            if (array_key_exists('name', $fields) && filled($fields['name'])) {
                $changes['name'] = mb_substr(trim((string) $fields['name']), 0, 100);
            }
            if (array_key_exists('timezone', $fields)) {
                $changes['timezone'] = $fields['timezone'];
            }
            if (array_key_exists('days', $fields)) {
                $changes['days'] = self::normalizeDays($fields['days'] ?? []);
            }
            if (array_key_exists('away_message', $fields)) {
                $changes['away_message'] = $this->awayMessage($fields['away_message']);
            }

            $schedule->fill($changes)->save();

            foreach ($schedule->connections()->get() as $connection) {
                $this->writeCopy($connection, $schedule, $this->enabled($connection));
            }
        });

        return $schedule->refresh();
    }

    /**
     * Point a connection at a schedule and copy the hours onto it. `$enabled`
     * null keeps what the connection had (on when it had nothing — linking a
     * schedule to a connection with no hours is asking for them).
     */
    public function link(Connection $connection, ServiceHourSchedule $schedule, ?bool $enabled = null): void
    {
        $this->writeCopy($connection, $schedule, $enabled ?? $this->enabled($connection, default: true));
    }

    /**
     * Stop following the library. The copy stays, switched off: the
     * connection no longer keeps these hours, and leaving it switched on would
     * keep gating handoffs by a schedule nobody can see in Settings.
     */
    public function unlink(Connection $connection): void
    {
        $config = $connection->service_hours ?: [];
        $config['enabled'] = false;

        $connection->forceFill([
            'service_hour_schedule_id' => null,
            'service_hours' => $config,
        ])->save();

        broadcast(new ConnectionUpdated($connection));
    }

    /**
     * Make exactly `$connectionIds` follow the schedule (Settings → the
     * schedule → Connections). Newly added ones are switched on; removed ones
     * are unlinked. Ids outside the workspace, and email, are ignored.
     */
    public function syncConnections(ServiceHourSchedule $schedule, array $connectionIds): void
    {
        $wanted = Connection::query()
            ->where('tenant_id', $schedule->tenant_id)
            ->where('channel', '!=', Channel::Email->value)
            ->whereIn('id', array_map('intval', $connectionIds))
            ->get();

        DB::transaction(function () use ($schedule, $wanted) {
            $schedule->connections()
                ->whereNotIn('id', $wanted->pluck('id'))
                ->get()
                ->each(fn (Connection $connection) => $this->unlink($connection));

            foreach ($wanted as $connection) {
                if ((int) $connection->service_hour_schedule_id === (int) $schedule->id) {
                    continue;
                }
                $this->link($connection, $schedule, true);
            }
        });
    }

    /** A name not already used in the workspace: "Loja" → "Loja (2)". */
    public function uniqueName(Tenant $tenant, string $name, ?int $ignoreId = null): string
    {
        $base = mb_substr(trim($name) !== '' ? trim($name) : 'Horário', 0, 92);
        $taken = $tenant->serviceHourSchedules()
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->pluck('name')
            ->map(fn ($n) => mb_strtolower($n))
            ->all();

        $candidate = $base;
        for ($i = 2; in_array(mb_strtolower($candidate), $taken, true); $i++) {
            $candidate = "{$base} ({$i})";
        }

        return $candidate;
    }

    /** The schedule as the connection copy stores it. */
    public static function config(ServiceHourSchedule $schedule, bool $enabled): array
    {
        return [
            'enabled' => $enabled,
            'timezone' => $schedule->timezone,
            'days' => self::normalizeDays($schedule->days ?? []),
            'away_message' => (string) ($schedule->away_message ?? ''),
        ];
    }

    private function writeCopy(Connection $connection, ServiceHourSchedule $schedule, bool $enabled): void
    {
        $connection->forceFill([
            'service_hour_schedule_id' => $schedule->id,
            'service_hours' => self::config($schedule, $enabled),
        ])->save();

        broadcast(new ConnectionUpdated($connection));
    }

    private function enabled(Connection $connection, bool $default = false): bool
    {
        $config = $connection->service_hours;

        return is_array($config) && array_key_exists('enabled', $config)
            ? (bool) $config['enabled']
            : $default;
    }

    private function awayMessage(mixed $message): ?string
    {
        $message = is_string($message) ? trim($message) : '';

        return $message !== '' ? $message : null;
    }
}
