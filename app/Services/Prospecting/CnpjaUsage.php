<?php

namespace App\Services\Prospecting;

use App\Models\ProspectSearch;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * How much of the CNPJá quota this month's searches have spent.
 *
 * CNPJá's API has no endpoint for the quota left — it is only shown in their
 * own dashboard — so the number is rebuilt from what each search recorded:
 * `stats.cnpj_queries`, the cached queries CNPJá billed for the pages it read
 * (one per record, at least one per page). Searches from before that key
 * existed fall back to `cnpj_records`, which is the same number except for
 * empty pages.
 *
 * Why it matters: when the quota runs out (and no overage budget is set)
 * CNPJá answers 402, every search after that quietly loses its CNPJ half
 * (`cnpj_no_credit`), and the workspace that paid for the search sees fewer
 * businesses with no idea why. The Health page warns before that point.
 *
 * ⚠️ An estimate, not CNPJá's meter: a search whose job died mid-read records
 * nothing, and the same key used anywhere else (a script, CNPJá's own web
 * app) spends from the same quota without passing through here. When the two
 * disagree, CNPJá's dashboard (Settings › Usage) is right.
 */
class CnpjaUsage
{
    /** CNPJá is a Brazilian company; its usage period turns over on Brazil's calendar. */
    private const TIMEZONE = 'America/Sao_Paulo';

    /**
     * @return array{
     *     period_start: string, period_end: string, renewal_day: int,
     *     quota: int, used: int, remaining: int, pct: float|null, warn_pct: int,
     *     searches: int, records: int, places: int, businesses: int,
     *     tenants: list<array{tenant_id: int, tenant: string|null, searches: int, queries: int}>
     * }
     */
    public function summary(?CarbonImmutable $now = null): array
    {
        [$start, $end] = self::period($now);

        $quota = ProspectingConfig::cnpjaMonthlyQuota();
        $used = $records = $places = $businesses = $searches = 0;
        $byTenant = [];

        ProspectSearch::query()
            ->select(['id', 'tenant_id', 'stats'])
            ->whereNotNull('started_at')
            ->where('started_at', '>=', $start->utc())
            ->where('started_at', '<', $end->utc())
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$used, &$records, &$places, &$businesses, &$searches, &$byTenant) {
                foreach ($rows as $search) {
                    $stats = (array) $search->stats;
                    $queries = self::queriesOf($stats);

                    $searches++;
                    $used += $queries;
                    $records += (int) ($stats['cnpj_records'] ?? 0);
                    $places += (int) ($stats['cnpj_places'] ?? 0);
                    $businesses += (int) ($stats['cnpj_businesses'] ?? 0);

                    $byTenant[$search->tenant_id] ??= ['tenant_id' => (int) $search->tenant_id, 'searches' => 0, 'queries' => 0];
                    $byTenant[$search->tenant_id]['searches']++;
                    $byTenant[$search->tenant_id]['queries'] += $queries;
                }
            });

        usort($byTenant, fn (array $a, array $b) => $b['queries'] <=> $a['queries']);
        $top = array_slice($byTenant, 0, 10);

        // An operator cannot act on a tenant id.
        $names = Tenant::query()
            ->whereIn('id', array_column($top, 'tenant_id'))
            ->with('user:id,name')
            ->get()
            ->mapWithKeys(fn (Tenant $tenant) => [$tenant->id => $tenant->user?->name])
            ->all();

        return [
            'period_start' => $start->toIso8601String(),
            'period_end' => $end->toIso8601String(),
            'renewal_day' => ProspectingConfig::cnpjaRenewalDay(),
            'quota' => $quota,
            'used' => $used,
            'remaining' => max(0, $quota - $used),
            'pct' => $quota > 0 ? round($used / $quota * 100, 1) : null,
            'warn_pct' => (int) config('prospecting.cnpja.warn_pct', 80),
            'searches' => $searches,
            'records' => $records,
            'places' => $places,
            'businesses' => $businesses,
            'tenants' => array_map(fn (array $row) => [...$row, 'tenant' => $names[$row['tenant_id']] ?? null], $top),
        ];
    }

    /**
     * The usage period `$now` falls in: from the last renewal day at midnight
     * (Brazil) to the next one.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function period(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::TIMEZONE);
        $day = ProspectingConfig::cnpjaRenewalDay();

        $start = $now->startOfMonth()->setDay($day)->startOfDay();

        if ($start->greaterThan($now)) {
            $start = $start->subMonthNoOverflow();
        }

        return [$start, $start->addMonthNoOverflow()];
    }

    /** @param  array<string, mixed>  $stats */
    public static function queriesOf(array $stats): int
    {
        if (isset($stats['cnpj_queries'])) {
            return (int) $stats['cnpj_queries'];
        }

        return (int) ($stats['cnpj_records'] ?? 0);
    }
}
