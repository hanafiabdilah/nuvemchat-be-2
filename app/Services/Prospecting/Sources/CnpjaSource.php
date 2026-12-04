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
 * The Receita Federal register, searched through CNPJá's `GET /office`:
 * active establishments with the chosen CNAEs in the chosen municipality.
 *
 * ⚠️ Receita publishes the register only as a monthly bulk download — there
 * is no official search by activity and city — so this goes through CNPJá,
 * which indexes it. Parameter names are those of CNPJá's own SDK
 * (devaction-labs/cnpja-php); its public docs refuse automated reads. Billing:
 * one credit per ten records returned; pages are read only until the search's
 * own cap is reached.
 *
 * ⚠️ Two filters on different fields are ANDed, so "primary OR secondary
 * activity" is two queries whose results are united here, not one.
 */
class CnpjaSource
{
    /** Receita's "Ativa" status in CNPJá's ids. */
    private const STATUS_ACTIVE = 2;

    /**
     * @return array{places: list<FoundPlace>, warnings: list<string>, records: int}
     */
    public function search(ProspectSearch $search): array
    {
        $key = ProspectingConfig::cnpjaApiKey();

        if ($key === null) {
            return ['places' => [], 'warnings' => ['cnpj_not_configured'], 'records' => 0];
        }

        $cnaes = array_values(array_filter((array) $search->cnaes, fn ($id) => is_string($id) && ProspectingCatalog::isCnae($id)));

        if ($cnaes === []) {
            return ['places' => [], 'warnings' => ['cnpj_no_activities'], 'records' => 0];
        }

        $base = [
            'address.municipality.in' => (string) $search->municipality_id,
            'status.id.in' => (string) self::STATUS_ACTIVE,
        ];

        if ($search->filter('head_only')) {
            $base['head.eq'] = 'true';
        }

        if ($search->filter('exclude_mei')) {
            $base['company.simei.optant.eq'] = 'false';
        }

        if ($search->filter('with_phone')) {
            $base['phones.ex'] = 'true';
        }

        $queries = [[...$base, 'mainActivity.id.in' => implode(',', $cnaes)]];

        if ($search->include_secondary) {
            $queries[] = [...$base, 'sideActivities.id.in' => implode(',', $cnaes)];
        }

        $places = [];
        $roots = [];
        $records = 0;
        $warnings = [];
        $deadline = microtime(true) + (int) config('prospecting.cnpja.time_budget', 110);

        foreach ($queries as $query) {
            try {
                foreach ($this->pages($key, $query, $search->max_results, $deadline) as $office) {
                    $records++;
                    $place = $this->place($office);

                    if ($place === null || isset($places[$place->sourceId])) {
                        continue;
                    }

                    // The cap counts businesses, not establishments: a chain's
                    // branches arrive together and must not crowd others out
                    // by one each.
                    if (! isset($roots[$place->cnpjRoot()]) && count($roots) >= $search->max_results) {
                        continue;
                    }

                    $roots[$place->cnpjRoot()] = true;
                    $places[$place->sourceId] = $place;
                }
            } catch (SourceException $e) {
                $warnings[] = $e->reason;
                break;
            }
        }

        return ['places' => array_values($places), 'warnings' => $warnings, 'records' => $records];
    }

    /**
     * @param  array<string, string>  $query
     * @return \Generator<int, array<string, mixed>>
     */
    private function pages(string $key, array $query, int $wanted, float $deadline): \Generator
    {
        $config = config('prospecting.cnpja');
        $size = (int) $config['page_size'];
        $params = [...$query, 'limit' => $size];
        $pages = (int) ceil($wanted / $size) + (int) $config['extra_pages'];

        for ($page = 0; $page < $pages; $page++) {
            if ($page > 0 && microtime(true) >= $deadline) {
                throw new SourceException('cnpj_partial');
            }

            try {
                $response = Http::baseUrl(rtrim((string) $config['base_url'], '/'))
                    ->withHeaders(['Authorization' => $key])
                    ->acceptJson()
                    ->timeout((int) $config['timeout'])
                    ->get('/office', $params);
            } catch (Throwable $e) {
                Log::warning('Prospecting: CNPJá unreachable', ['error' => $e->getMessage()]);

                throw new SourceException('cnpj_unavailable');
            }

            if (! $response->successful()) {
                Log::warning('Prospecting: CNPJá refused the search', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 500),
                ]);

                throw new SourceException(match ($response->status()) {
                    401, 403 => 'cnpj_unauthorized',
                    402 => 'cnpj_no_credit',
                    429 => 'cnpj_rate_limited',
                    400 => 'cnpj_rejected',
                    default => 'cnpj_unavailable',
                });
            }

            foreach ((array) $response->json('records', []) as $office) {
                if (is_array($office)) {
                    yield $office;
                }
            }

            $next = $response->json('next');

            if (! is_string($next) || $next === '') {
                return;
            }

            // The token stands for the whole query; nothing else may be sent with it.
            $params = ['token' => $next];
        }
    }

    /** @param  array<string, mixed>  $office */
    private function place(array $office): ?FoundPlace
    {
        $cnpj = preg_replace('/\D/', '', (string) ($office['taxId'] ?? ''));

        if (strlen((string) $cnpj) !== 14) {
            return null;
        }

        $company = (array) ($office['company'] ?? []);
        $address = (array) ($office['address'] ?? []);
        $legal = trim((string) ($company['name'] ?? ''));
        $alias = trim((string) ($office['alias'] ?? ''));

        $phones = [];
        foreach ((array) ($office['phones'] ?? []) as $phone) {
            if ($number = ProspectPhone::fromParts($phone['area'] ?? null, $phone['number'] ?? null)) {
                $phones[] = $number;
            }
        }

        $emails = [];
        foreach ((array) ($office['emails'] ?? []) as $email) {
            $value = strtolower(trim((string) ($email['address'] ?? '')));
            if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $value;
            }
        }

        $street = trim(implode(', ', array_filter([
            trim(implode(' ', array_filter([$address['street'] ?? null, $address['number'] ?? null]))),
            $address['details'] ?? null,
            $address['district'] ?? null,
        ])));

        $size = $company['size']['acronym'] ?? $company['size']['text'] ?? null;

        return new FoundPlace(
            source: 'cnpj',
            sourceId: $cnpj,
            name: $alias !== '' ? $alias : ($legal !== '' ? $legal : $cnpj),
            legalName: $legal !== '' ? $legal : null,
            cnpj: $cnpj,
            head: isset($office['head']) ? (bool) $office['head'] : null,
            category: isset($office['mainActivity']['text']) ? (string) $office['mainActivity']['text'] : null,
            size: is_string($size) ? $size : null,
            mei: isset($company['simei']['optant']) ? (bool) $company['simei']['optant'] : null,
            address: $street !== '' ? $street : null,
            city: isset($address['city']) ? (string) $address['city'] : null,
            uf: isset($address['state']) ? (string) $address['state'] : null,
            postcode: isset($address['zip']) ? (string) $address['zip'] : null,
            lat: isset($address['latitude']) ? (float) $address['latitude'] : null,
            lng: isset($address['longitude']) ? (float) $address['longitude'] : null,
            phones: array_values(array_unique($phones)),
            emails: array_values(array_unique($emails)),
        );
    }
}
