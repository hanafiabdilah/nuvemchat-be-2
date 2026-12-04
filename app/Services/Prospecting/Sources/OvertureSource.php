<?php

namespace App\Services\Prospecting\Sources;

use App\Models\ProspectSearch;
use App\Services\Prospecting\FoundPlace;
use App\Services\Prospecting\ProspectingCatalog;
use App\Services\Prospecting\ProspectPhone;
use App\Services\Prospecting\SearchArea;
use App\Services\Prospecting\WebLinks;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Overture Maps Places, read with the DuckDB CLI straight from the public
 * bucket: places of the chosen categories inside the search's box.
 *
 * This is the half that finds businesses with no CNPJ — Overture's places come
 * from Facebook pages, Foursquare and others, whatever the business's legal
 * status. CDLA Permissive 2.0 / Apache 2.0: storing them is allowed, with
 * attribution (the dashboard credits Overture under the list).
 *
 * No API exists; the data is GeoParquet. DuckDB reads only the row groups
 * whose bounding-box statistics overlap the search, so one city takes ~30–45 s
 * and a few MB of traffic, not the 10+ GB of the whole theme. That is why it
 * runs in a job, and why the binary must be on the image (DUCKDB_PATH).
 */
class OvertureSource
{
    /**
     * @return array{places: list<FoundPlace>, warnings: list<string>, records: int}
     */
    public function search(ProspectSearch $search): array
    {
        $categories = array_values(array_filter((array) $search->categories, fn ($id) => is_string($id) && ProspectingCatalog::isCategory($id)));

        if ($categories === []) {
            return ['places' => [], 'warnings' => ['overture_no_categories'], 'records' => 0];
        }

        $box = SearchArea::boxFor($search);

        if ($box === null) {
            return ['places' => [], 'warnings' => ['overture_no_area'], 'records' => 0];
        }

        $limit = min(15000, max(1, $search->max_results) * (int) config('prospecting.overture.oversample', 3));

        try {
            $rows = $this->query($categories, $box, $limit);
        } catch (SourceException $e) {
            return ['places' => [], 'warnings' => [$e->reason], 'records' => 0];
        }

        $places = [];
        foreach ($rows as $row) {
            $place = $this->place($row);

            if ($place !== null && SearchArea::inside($search, $place->lat, $place->lng)) {
                $places[] = $place;
            }
        }

        return ['places' => $places, 'warnings' => [], 'records' => count($rows)];
    }

    /**
     * The SQL DuckDB runs. Every value interpolated here is checked first:
     * categories against the shipped taxonomy (snake case), the box as floats,
     * the release against its pattern.
     *
     * @param  list<string>  $categories
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     */
    public function sql(array $categories, array $box, int $limit, string $output): string
    {
        $config = config('prospecting.overture');
        $release = (string) $config['release'];

        if (! preg_match('/^\d{4}-\d{2}-\d{2}\.\d+$/', $release)) {
            throw new SourceException('overture_bad_release');
        }

        $bucket = rtrim((string) $config['bucket'], '/');
        $list = implode(',', array_map(fn (string $c) => "'".preg_replace('/[^a-z0-9_]/', '', $c)."'", $categories));
        [$minLng, $minLat, $maxLng, $maxLat] = array_map(fn ($v) => sprintf('%.6F', (float) $v), $box);
        $extensions = $this->quote(storage_path('app/duckdb/extensions'));
        // The PHP processes run as www-data, whose home is not writable; DuckDB
        // keeps its own files under the home directory unless told otherwise.
        $home = $this->quote(storage_path('app/duckdb'));
        $memory = preg_replace('/[^0-9A-Za-z]/', '', (string) $config['memory_limit']);
        $threads = max(1, (int) $config['threads']);
        $region = preg_replace('/[^a-z0-9-]/', '', (string) $config['region']);
        $out = $this->quote($output);

        return <<<SQL
SET home_directory={$home};
SET extension_directory={$extensions};
SET memory_limit='{$memory}';
SET threads={$threads};
INSTALL httpfs;
LOAD httpfs;
CREATE OR REPLACE SECRET overture (TYPE s3, PROVIDER config, REGION '{$region}');
COPY (
  SELECT id,
         names.primary AS name,
         taxonomy.primary AS category,
         confidence,
         websites,
         socials,
         emails,
         phones,
         brand.names.primary AS brand,
         addresses,
         bbox.xmin AS lng,
         bbox.ymin AS lat
  FROM read_parquet('{$bucket}/{$release}/theme=places/type=place/*', hive_partitioning=1)
  WHERE bbox.xmin BETWEEN {$minLng} AND {$maxLng}
    AND bbox.ymin BETWEEN {$minLat} AND {$maxLat}
    AND list_has_any(taxonomy.hierarchy, [{$list}])
    AND (operating_status IS NULL OR operating_status = 'open')
    AND coalesce(confidence, 1) > 0
  ORDER BY confidence DESC NULLS LAST
  LIMIT {$limit}
) TO {$out} (FORMAT JSON, ARRAY true);
SQL;
    }

    /**
     * @param  list<string>  $categories
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return list<array<string, mixed>>
     */
    private function query(array $categories, array $box, int $limit): array
    {
        $dir = storage_path('app/duckdb/tmp');
        File::ensureDirectoryExists($dir);
        File::ensureDirectoryExists(storage_path('app/duckdb/extensions'));
        $output = $dir.'/'.Str::uuid().'.json';

        try {
            $result = Process::timeout((int) config('prospecting.overture.timeout', 150))
                ->input($this->sql($categories, $box, $limit, $output))
                ->run([(string) config('prospecting.overture.duckdb_path', 'duckdb')]);
        } catch (SourceException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Prospecting: DuckDB could not run', ['error' => $e->getMessage()]);
            File::delete($output);

            throw new SourceException('overture_unavailable');
        }

        if (! $result->successful() || ! is_file($output)) {
            Log::warning('Prospecting: Overture query failed', [
                'exit' => $result->exitCode(),
                'error' => mb_substr($result->errorOutput(), 0, 800),
            ]);
            File::delete($output);

            throw new SourceException('overture_unavailable');
        }

        $rows = json_decode((string) file_get_contents($output), true);
        File::delete($output);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /** @param  array<string, mixed>  $row */
    private function place(array $row): ?FoundPlace
    {
        $name = trim((string) ($row['name'] ?? ''));
        $id = (string) ($row['id'] ?? '');

        if ($name === '' || $id === '') {
            return null;
        }

        $websites = [];
        $socials = [];
        $whatsapps = [];

        foreach ([...(array) ($row['websites'] ?? []), ...(array) ($row['socials'] ?? [])] as $url) {
            if (! is_string($url) || trim($url) === '') {
                continue;
            }

            $kind = WebLinks::classify($url);

            if ($kind === WebLinks::WHATSAPP) {
                if ($number = ProspectPhone::fromWhatsappLink($url)) {
                    $whatsapps[] = $number;
                }
            } elseif ($kind === WebLinks::SOCIAL) {
                if (WebLinks::isProfile($url)) {
                    $socials[] = WebLinks::canonicalProfile($url);
                }
            } elseif ($kind === WebLinks::BIO || $kind === WebLinks::SITE) {
                $websites[] = WebLinks::withScheme($url);
            }
        }

        $phones = [];
        foreach ((array) ($row['phones'] ?? []) as $phone) {
            if (is_string($phone) && ($number = ProspectPhone::normalize($phone))) {
                $phones[] = $number;
            }
        }

        $emails = [];
        foreach ((array) ($row['emails'] ?? []) as $email) {
            $email = strtolower(trim((string) $email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }

        $address = (array) (($row['addresses'] ?? [])[0] ?? []);
        $region = (string) ($address['region'] ?? '');

        return new FoundPlace(
            source: 'overture',
            sourceId: $id,
            name: $name,
            category: ProspectingCatalog::categoryName((string) ($row['category'] ?? '')) ?? ($row['category'] ?? null),
            address: isset($address['freeform']) && $address['freeform'] !== ($address['locality'] ?? null) ? (string) $address['freeform'] : null,
            city: isset($address['locality']) ? (string) $address['locality'] : null,
            uf: $region !== '' ? strtoupper(substr($region, -2)) : null,
            postcode: isset($address['postcode']) ? (string) $address['postcode'] : null,
            lat: isset($row['lat']) ? (float) $row['lat'] : null,
            lng: isset($row['lng']) ? (float) $row['lng'] : null,
            phones: array_values(array_unique($phones)),
            emails: array_values(array_unique($emails)),
            websites: array_values(array_unique($websites)),
            socials: array_values(array_unique($socials)),
            whatsapps: array_values(array_unique($whatsapps)),
            brand: isset($row['brand']) && is_string($row['brand']) ? $row['brand'] : null,
            confidence: isset($row['confidence']) ? (float) $row['confidence'] : null,
        );
    }

    private function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
