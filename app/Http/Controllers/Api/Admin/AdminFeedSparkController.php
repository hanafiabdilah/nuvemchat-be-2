<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\FeedSparkException;
use App\Http\Controllers\Controller;
use App\Services\FeedSpark\FeedSparkClient;
use App\Services\FeedSpark\FeedSparkConfig;

/**
 * Back Office → Integrations → Feed Spark: proving the partner key works.
 *
 * Reads the account of an id nobody has (`GET /accounts/{id}`): Feed Spark
 * answers `{linked:false}` to a good key and 401 to a bad one, and the read
 * creates nothing on either side. Operators see Feed Spark's own words on
 * failure — they are the ones who fix it.
 */
class AdminFeedSparkController extends Controller
{
    public const PROBE_ID = 'pingly-connection-test';

    public function test(FeedSparkClient $client)
    {
        if (! FeedSparkConfig::configured()) {
            return response()->json(['ok' => false, 'message' => 'No Feed Spark API key saved.'], 422);
        }

        try {
            $account = $client->account(self::PROBE_ID);
        } catch (FeedSparkException $e) {
            return response()->json([
                'ok' => false,
                'status' => $e->status,
                'code' => $e->errorCode,
                'message' => $e->status === 0
                    ? 'Feed Spark unreachable: '.$e->upstreamMessage
                    : "Feed Spark answered {$e->status} ({$e->errorCode})".($e->upstreamMessage ? ': '.$e->upstreamMessage : ''),
            ], 502);
        }

        return response()->json([
            'ok' => true,
            'linked' => (bool) ($account['linked'] ?? false),
            'base_url' => FeedSparkConfig::baseUrl(),
        ]);
    }
}
