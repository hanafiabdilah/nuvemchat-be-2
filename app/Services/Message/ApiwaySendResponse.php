<?php

namespace App\Services\Message;

use App\Exceptions\UpstreamServiceException;
use App\Support\Errors\UpstreamError;
use App\Support\Errors\UpstreamProvider;
use Illuminate\Http\Client\Response;

/**
 * Reads what the API Way core answered to a `send-*` call.
 *
 * Three answers, not two. Besides "taken" and "refused" there is "nobody
 * knows": the answer was lost on the way, or the core is still working on an
 * earlier attempt at the same message (409). Stored as sent, nobody learns the
 * customer got nothing; reported as failed, the agent sends it again and the
 * customer may get it twice.
 *
 * A timeout the core reports is a refusal. Since 30 Nov 2026 it cancels the
 * send to WhatsApp when its time runs out (said by the API Way team; the send
 * log's documentation still describes the old way). Before that such a message
 * may have gone out, which is why bodyLeavesItOpen() can be asked either way.
 *
 * The bodies these rules were written from, all but one from production:
 *
 *   {"error":"node_error","message":"node unreachable: Post \"http://…/chat/send/document\": context deadline exceeded"}
 *   {"error":"node_error","message":"node unreachable: Post \"http://…/user/check\": context deadline exceeded"}
 *   {"error":"node_error","message":"failed to upload file: failed to execute request: Post \"https://media-….cdn.whatsapp.net/…\": …"}
 *   {"error":"node_error","message":"failed to check if users are on WhatsApp: failed to send usync query: …"}
 *   {"error":"node_error","message":"no session"}
 *   {"error":"idempotency_key_in_progress"} (409, from the API Way team's description)
 *   {"error":"instance_not_connected","message":"A instância está desconectada do WhatsApp. …"}
 *   {"error":"whatsapp_rejected","message":"O WhatsApp recusou o envio (código 403)."}
 *   {"error":"not_found","message":"number not on whatsapp"}
 */
final class ApiwaySendResponse
{
    /**
     * Failures from before there was a message to send, whatever else the
     * sentence says: looking the number up, never getting a connection, and
     * putting the file on WhatsApp's servers — which comes before the message
     * that points at it, so even a timeout there means nothing went out.
     */
    private const BEFORE_SENDING = ['/user/check', 'usync', 'dial tcp', 'failed to upload file'];

    /** The core's time ran out. It cancels the send when that happens. */
    private const TIMED_OUT = ['deadline exceeded'];

    /** The request went out and its answer never came back. */
    private const ANSWER_LOST = ['timeout', 'timed out', 'unexpected eof', ': eof', 'connection reset'];

    /** The core is still working on an earlier attempt with the same Idempotency-Key. */
    private const IN_PROGRESS = ['idempotency_key_in_progress'];

    /** Taken by the core: sent on the spot, or put in its queue (202). */
    public static function accepted(Response $response): bool
    {
        $body = $response->json();

        return $response->successful()
            && is_array($body)
            && ($body['success'] ?? true) !== false
            && blank($body['error'] ?? null);
    }

    /** Not accepted, but not refused either. Only asked once accepted() said no. */
    public static function mayHaveBeenDelivered(Response $response): bool
    {
        $body = $response->json();

        // A refusal always comes as the core's JSON. Anything else — a proxy's
        // error page, an empty reply — says nothing about the send, unless its
        // status already says the request was turned away.
        if (! is_array($body)) {
            return ! $response->clientError() || $response->status() === 408;
        }

        return self::bodyLeavesItOpen($body);
    }

    /**
     * The same question about a body alone — what a stored message still has.
     *
     * @param  array<string, mixed>  $body
     * @param  bool  $timeoutCancels  False for a message from before the core
     *                                cancelled what it gave up on.
     */
    public static function bodyLeavesItOpen(array $body, bool $timeoutCancels = true): bool
    {
        if (self::says($body, self::IN_PROGRESS)) {
            return true;
        }

        if (self::says($body, self::BEFORE_SENDING)) {
            return false;
        }

        if (self::timedOut($body)) {
            return ! $timeoutCancels;
        }

        return self::says($body, self::ANSWER_LOST);
    }

    /**
     * The refusal as an exception: our words outside, the core's in the log.
     *
     * @param  array<string, mixed>  $context
     */
    public static function refusal(Response $response, array $context): UpstreamServiceException
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];

        return UpstreamError::exception(
            UpstreamProvider::ApiwayCore,
            self::text($body, 'message') ?? self::text($body, 'error') ?? mb_substr($response->body(), 0, 500),
            // Told apart from the node's other errors: "try again" is the
            // whole of what there is to do about this one.
            upstreamCode: self::timedOut($body) ? 'send_timeout' : self::text($body, 'error'),
            status: $response->status(),
            context: $context,
        );
    }

    /** @param  array<string, mixed>  $body */
    private static function timedOut(array $body): bool
    {
        return self::text($body, 'error') === 'timeout' || self::says($body, self::TIMED_OUT);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $markers
     */
    private static function says(array $body, array $markers): bool
    {
        $said = mb_strtolower(self::text($body, 'error').' '.self::text($body, 'message'));

        foreach ($markers as $marker) {
            if (str_contains($said, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $body */
    private static function text(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
