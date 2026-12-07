<?php

namespace App\Services\Prospecting\Sources;

use App\Models\ProspectSearch;
use App\Services\Prospecting\FoundPlace;
use App\Services\Prospecting\ProspectingCatalog;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\Prospecting\ProspectPhone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Receita Federal register, searched through CNPJá's API v2
 * (`GET /v2/establishments`): active establishments with the chosen CNAEs in
 * the chosen municipality.
 *
 * ⚠️ Receita publishes the register only as a monthly bulk download — there
 * is no official search by activity and city — so this goes through CNPJá,
 * which indexes it (decided Dec 2026: no local import, the API for good).
 * Contract from the official docs: cnpja.com/en-us/docs/api/cnpj-search.md
 * (the HTML pages refuse automated reads; the `.md` copies do not).
 *
 * Billing (Metering Rules 2026-12-01): one *cached query* per record
 * returned, at least one per page, including pages read with `cursor`. So
 * the page size follows the search's own cap and paging stops as soon as
 * enough businesses arrived — every record read past that is paid for and
 * thrown away.
 */
class CnpjaSource
{
    /** Tax regimes that are not MEI (SIMEI), for "leave out MEI". */
    private const NOT_MEI = [
        'ACTUAL_PROFIT', 'PRESUMED_PROFIT', 'ARBITRATED_PROFIT',
        'SIMPLES_NACIONAL', 'SIMPLES_NACIONAL_HYBRID', 'NOT_APPLICABLE',
    ];

    private const SIZES = ['MICRO' => 'ME', 'SMALL' => 'EPP', 'OTHER' => 'Demais'];

    /**
     * `records` is what arrived; `queries` is what CNPJá bills for it — one
     * per record, at least one per page read, so an empty search still costs
     * one. That second number is the one the Back Office adds up against the
     * monthly quota (CnpjaUsage).
     *
     * @return array{places: list<FoundPlace>, warnings: list<string>, records: int, queries: int, total: int|null}
     */
    public function search(ProspectSearch $search): array
    {
        $key = ProspectingConfig::cnpjaApiKey();

        if ($key === null) {
            return ['places' => [], 'warnings' => ['cnpj_not_configured'], 'records' => 0, 'queries' => 0, 'total' => null];
        }

        $cnaes = array_values(array_filter((array) $search->cnaes, fn ($id) => is_string($id) && ProspectingCatalog::isCnae($id)));

        if ($cnaes === []) {
            return ['places' => [], 'warnings' => ['cnpj_no_activities'], 'records' => 0, 'queries' => 0, 'total' => null];
        }

        $query = [
            'address.municipality.in' => (string) $search->municipality_id,
            'status.code.in' => 'ACTIVE',
        ];

        // Primary or secondary activity is one filter in v2.
        if ($search->include_secondary) {
            $query['economicActivities.code.some'] = implode(',', $cnaes);
        } else {
            $query['primaryActivity.code.in'] = implode(',', $cnaes);
        }

        if ($search->filter('head_only')) {
            $query['type.code.in'] = 'HEAD';
        }

        if ($search->filter('exclude_mei')) {
            $query['company.taxRegime.type.code.in'] = implode(',', self::NOT_MEI);
        }

        if ($search->filter('with_phone')) {
            $query['phones.gte'] = '1';
        }

        $places = [];
        $roots = [];
        $records = 0;
        $queries = 0;
        $total = null;
        $warnings = [];

        try {
            foreach ($this->pages($key, $query, $search->max_results, $roots, $total, $queries) as $record) {
                $records++;
                $place = $this->place($record);

                // The API may repeat a record across pages ("results are not
                // frozen"): drop duplicates by CNPJ.
                if ($place === null || isset($places[$place->sourceId])) {
                    continue;
                }

                // The cap counts businesses, not establishments: a chain's
                // branches arrive together and must not crowd others out by
                // one each.
                if (! isset($roots[$place->cnpjRoot()]) && count($roots) >= $search->max_results) {
                    continue;
                }

                $roots[$place->cnpjRoot()] = true;
                $places[$place->sourceId] = $place;
            }
        } catch (SourceException $e) {
            $warnings[] = $e->reason;
        }

        return ['places' => array_values($places), 'warnings' => $warnings, 'records' => $records, 'queries' => $queries, 'total' => $total];
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, true>  $roots  filled by the caller as records arrive
     * @param  int  $queries  what CNPJá bills for the pages read: one per
     *                        record, at least one per page. A refused page
     *                        (4xx) or a failure (5xx) is not billed and never
     *                        reaches this count.
     * @return \Generator<int, array<string, mixed>>
     */
    private function pages(string $key, array $query, int $wanted, array &$roots, ?int &$total, int &$queries): \Generator
    {
        $config = config('prospecting.cnpja');
        $size = max(1, min(1000, $wanted));
        $params = [...$query, 'limit' => $size];
        $pages = (int) ceil($wanted / $size) + (int) $config['extra_pages'];
        $deadline = microtime(true) + (int) config('prospecting.cnpja.time_budget', 110);

        for ($page = 0; $page < $pages; $page++) {
            if ($page > 0 && microtime(true) >= $deadline) {
                throw new SourceException('cnpj_partial');
            }

            $response = $this->get($key, $params);

            if ($page === 0 && is_numeric($response['total'] ?? null)) {
                $total = (int) $response['total'];
            }

            $queries += max(1, count((array) ($response['records'] ?? [])));

            foreach ((array) ($response['records'] ?? []) as $record) {
                if (is_array($record)) {
                    yield $record;
                }
            }

            // Enough businesses: every further record is paid for and dropped.
            if (count($roots) >= $wanted) {
                return;
            }

            $next = $response['nextCursor'] ?? null;

            if (! is_string($next) || $next === '') {
                return;
            }

            // The cursor carries the whole query; nothing else may go with it.
            $params = ['cursor' => $next];
        }
    }

    /** @return array<string, mixed> */
    private function get(string $key, array $params): array
    {
        $config = config('prospecting.cnpja');

        // One retry on the per-second rate limit: the docs ask for about a
        // second's wait, and a search should not fail over a burst.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = Http::baseUrl(rtrim((string) $config['base_url'], '/'))
                    ->withHeaders(['Authorization' => $key])
                    ->acceptJson()
                    ->timeout((int) $config['timeout'])
                    ->get('/v2/establishments', $params);
            } catch (Throwable $e) {
                Log::warning('Prospecting: CNPJá unreachable', ['error' => $e->getMessage()]);

                throw new SourceException('cnpj_unavailable');
            }

            if ($response->successful()) {
                return (array) $response->json();
            }

            $code = (string) $response->json('code', '');

            if ($response->status() === 429 && $attempt === 1) {
                usleep(1_200_000);

                continue;
            }

            Log::warning('Prospecting: CNPJá refused the search', [
                'status' => $response->status(),
                'code' => $code,
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new SourceException(match (true) {
                $response->status() === 401 => 'cnpj_unauthorized',
                $response->status() === 402 => 'cnpj_no_credit',
                $response->status() === 429 => 'cnpj_rate_limited',
                $code === 'PAGE_CURSOR_INVALID' => 'cnpj_partial',
                $response->status() === 400, $response->status() === 422 => 'cnpj_rejected',
                default => 'cnpj_unavailable',
            });
        }

        throw new SourceException('cnpj_rate_limited');
    }

    /** @param  array<string, mixed>  $record */
    private function place(array $record): ?FoundPlace
    {
        $cnpj = preg_replace('/\D/', '', (string) ($record['taxId'] ?? ''));

        if (strlen((string) $cnpj) !== 14) {
            return null;
        }

        $company = (array) ($record['company'] ?? []);
        $address = (array) ($record['address'] ?? []);
        $legal = trim((string) ($company['legalName'] ?? ''));
        $trade = trim((string) ($record['tradeName'] ?? ''));

        $phones = [];
        foreach ((array) ($record['phones'] ?? []) as $phone) {
            if ($number = ProspectPhone::normalize((string) ($phone['number'] ?? ''))) {
                $phones[] = $number;
            }
        }

        // An accounting firm's address is not the business's: it says
        // nothing about its website and would be a wrong contact.
        $emails = [];
        foreach ((array) ($record['emails'] ?? []) as $email) {
            $value = strtolower(trim((string) ($email['address'] ?? '')));
            if (($email['type']['code'] ?? null) !== 'ACCOUNTING' && filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $value;
            }
        }

        $street = trim(implode(', ', array_filter([
            trim(implode(' ', array_filter([$address['street'] ?? null, $address['number'] ?? null]))),
            $address['details'] ?? null,
            $address['district'] ?? null,
        ])));

        $sizeCode = $company['size']['code'] ?? null;
        $regime = $company['taxRegime']['type']['code'] ?? null;

        return new FoundPlace(
            source: 'cnpj',
            sourceId: $cnpj,
            name: $trade !== '' ? $trade : ($legal !== '' ? $legal : $cnpj),
            legalName: $legal !== '' ? $legal : null,
            cnpj: $cnpj,
            head: isset($record['type']['code']) ? $record['type']['code'] === 'HEAD' : null,
            category: isset($record['primaryActivity']['label']) ? (string) $record['primaryActivity']['label'] : null,
            size: is_string($sizeCode) ? (self::SIZES[$sizeCode] ?? $sizeCode) : null,
            mei: is_string($regime) ? $regime === 'SIMPLES_NACIONAL_SIMEI' : null,
            address: $street !== '' ? $street : null,
            city: isset($address['city']) ? (string) $address['city'] : null,
            uf: isset($address['state']) ? (string) $address['state'] : null,
            postcode: isset($address['postalCode']) ? (string) $address['postalCode'] : null,
            phones: array_values(array_unique($phones)),
            emails: array_values(array_unique($emails)),
        );
    }
}
