<?php

namespace App\Services\Prospecting;

use App\Models\ProspectSearch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ground a search covers.
 *
 * The CNPJ register only knows which municipality a company is in, so the
 * city is always the CNPJ half's area. Overture knows coordinates, so its half
 * reads a box: the municipality's own outline (IBGE's mesh), or a circle
 * around the search's centre when a radius is set. Results with coordinates
 * outside the circle are dropped afterwards — a box is only the cheap first cut.
 */
class SearchArea
{
    private const IBGE_MESH = 'https://servicodados.ibge.gov.br/api/v3/malhas/municipios/%d';

    /**
     * [minLng, minLat, maxLng, maxLat] of a municipality, from IBGE's mesh.
     * Cached for good — municipal borders do not move between deploys.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function municipalityBox(int $municipalityId): ?array
    {
        $key = "prospecting:municipality-box:{$municipalityId}";

        if ($box = Cache::get($key)) {
            return $box;
        }

        try {
            $response = Http::timeout(15)->acceptJson()->get(sprintf(self::IBGE_MESH, $municipalityId), [
                'formato' => 'application/vnd.geo+json',
                'qualidade' => 'minima',
            ]);
        } catch (Throwable $e) {
            Log::warning('Prospecting: IBGE mesh unreachable', ['municipality' => $municipalityId, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Prospecting: IBGE mesh refused', ['municipality' => $municipalityId, 'status' => $response->status()]);

            return null;
        }

        $points = [];
        foreach ((array) $response->json('features', []) as $feature) {
            self::collectPoints($feature['geometry']['coordinates'] ?? [], $points);
        }

        if ($points === []) {
            return null;
        }

        $box = [
            min(array_column($points, 0)),
            min(array_column($points, 1)),
            max(array_column($points, 0)),
            max(array_column($points, 1)),
        ];

        Cache::forever($key, $box);

        return $box;
    }

    /**
     * The search's area for the map, from what is already known — the circle,
     * or the municipality's box as cached when the search ran. Never fetched
     * here: the page polls this every few seconds, and an IBGE that does not
     * answer must not hold the page with it.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function knownBoxFor(ProspectSearch $search): ?array
    {
        if ($search->radius_km && $search->center_lat !== null && $search->center_lng !== null) {
            return self::circleBox($search->center_lat, $search->center_lng, $search->radius_km);
        }

        return Cache::get("prospecting:municipality-box:{$search->municipality_id}");
    }

    /** @return array{0: float, 1: float} [lat, lng] */
    public static function centreOf(array $box): array
    {
        return [($box[1] + $box[3]) / 2, ($box[0] + $box[2]) / 2];
    }

    /**
     * The box Overture is read in: the circle's when there is a radius, the
     * municipality's otherwise.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function boxFor(ProspectSearch $search): ?array
    {
        if ($search->radius_km && $search->center_lat !== null && $search->center_lng !== null) {
            return self::circleBox($search->center_lat, $search->center_lng, $search->radius_km);
        }

        return self::municipalityBox($search->municipality_id);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} */
    public static function circleBox(float $lat, float $lng, float $radiusKm): array
    {
        $dLat = $radiusKm / 111.32;
        $dLng = $radiusKm / (111.32 * max(0.01, cos(deg2rad($lat))));

        return [$lng - $dLng, $lat - $dLat, $lng + $dLng, $lat + $dLat];
    }

    /** Whether a point is inside the search's circle (always true without one). */
    public static function inside(ProspectSearch $search, ?float $lat, ?float $lng): bool
    {
        if (! $search->radius_km || $search->center_lat === null || $search->center_lng === null) {
            return true;
        }

        // No coordinates: the CNPJ register's companies are in the city, which
        // is all that can be said — they stay.
        if ($lat === null || $lng === null) {
            return true;
        }

        return self::distanceKm($search->center_lat, $search->center_lng, $lat, $lng) <= $search->radius_km;
    }

    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** @param  array<int, mixed>  $points */
    private static function collectPoints(mixed $coordinates, array &$points): void
    {
        if (! is_array($coordinates) || $coordinates === []) {
            return;
        }

        if (is_numeric($coordinates[0] ?? null) && is_numeric($coordinates[1] ?? null)) {
            $points[] = [(float) $coordinates[0], (float) $coordinates[1]];

            return;
        }

        foreach ($coordinates as $child) {
            self::collectPoints($child, $points);
        }
    }
}
