<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Prospecting\ProspectingConfig;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Back Office → Integrations → Prospecting: proving the CNPJá key works and
 * showing what is left to spend. Reads `GET /credit`, which costs nothing.
 *
 * Operators see CNPJá's own words on failure — they are the ones who fix it.
 */
class AdminProspectingController extends Controller
{
    public function test()
    {
        $key = ProspectingConfig::cnpjaApiKey();

        if ($key === null) {
            return response()->json(['ok' => false, 'message' => 'No CNPJá API key saved.'], 422);
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('prospecting.cnpja.base_url'), '/'))
                ->withHeaders(['Authorization' => $key])
                ->acceptJson()
                ->timeout(15)
                ->get('/credit');
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => 'CNPJá unreachable: '.$e->getMessage()], 502);
        }

        if (! $response->successful()) {
            return response()->json([
                'ok' => false,
                'status' => $response->status(),
                'message' => 'CNPJá answered '.$response->status().': '.mb_substr($response->body(), 0, 300),
            ], 502);
        }

        return response()->json([
            'ok' => true,
            'credits' => [
                'perpetual' => (int) $response->json('perpetual', 0),
                'transient' => (int) $response->json('transient', 0),
            ],
            'duckdb_path' => config('prospecting.overture.duckdb_path'),
            'overture_release' => config('prospecting.overture.release'),
            'enabled' => ProspectingConfig::enabled(),
        ]);
    }
}
