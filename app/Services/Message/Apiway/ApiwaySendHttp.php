<?php

namespace App\Services\Message\Apiway;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * How every `POST /v1/message/send-*` reaches the API Way core, and how long
 * one message may take because of it.
 *
 * Idempotency-Key is one per message, and the same on every attempt at it (the
 * URL first, then the file itself). With a key the core has already answered
 * it repeats that answer instead of sending again; while the first attempt is
 * still running it answers 409 `idempotency_key_in_progress`; after one that
 * failed, the same key may try again. Kept 7 days, 100 characters at most.
 *
 * ⚠️ TIMEOUT has to stay above the core's own limit (25 s for media, which
 * they may raise to 60 s). Hanging up first leaves us not knowing what the
 * core was about to say. And every job that sends has to outlast BUDGET: a job
 * killed mid-send takes its whole queue worker with it.
 */
final class ApiwaySendHttp
{
    public const CONNECT_TIMEOUT = 10;

    /** The whole request, connecting included. */
    public const TIMEOUT = 75;

    /** OutboundMedia's limit on fetching the file between the two attempts. */
    private const DOWNLOAD = 30;

    /** The slowest one message can be: the URL attempt, the download, the second attempt. */
    public const BUDGET = self::TIMEOUT + self::DOWNLOAD + self::TIMEOUT;

    /**
     * For the jobs that send: one message at its slowest, with room for the
     * work around it. The same as the `--timeout` the workers run with.
     *
     * ⚠️ Must stay under the queue's `retry_after` (config/queue.php). Past
     * that, the queue hands a job that is still running to a second worker.
     */
    public const JOB_TIMEOUT = 300;

    /**
     * How long a job that sends several messages may go on starting new ones.
     * One begun at the last moment still fits in JOB_TIMEOUT.
     */
    public const BATCH_SECONDS = self::JOB_TIMEOUT - self::BUDGET - 20;

    public static function request(string $token, string $idempotencyKey): PendingRequest
    {
        return Http::withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => $idempotencyKey,
        ])
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }
}
