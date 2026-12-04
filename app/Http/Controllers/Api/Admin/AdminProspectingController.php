<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Prospecting\ProspectingConfig;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Back Office → Integrations → Prospecting: proving the CNPJá key works.
 *
 * Calls `GET /v2/lists`, a list operation, which CNPJá's Metering Rules make
 * free. API v2 has no endpoint for the remaining quota — usage is only shown
 * in CNPJá's own dashboard (Settings › Usage) — so this proves the key, not
 * the balance. Operators see CNPJá's own words on failure: they fix it.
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
                ->get('/v2/lists', ['limit' => 1]);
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
            'duckdb_path' => config('prospecting.overture.duckdb_path'),
            'overture_release' => config('prospecting.overture.release'),
            'enabled' => ProspectingConfig::enabled(),
        ]);
    }
}
