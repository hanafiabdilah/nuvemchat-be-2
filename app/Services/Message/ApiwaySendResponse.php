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
 * knows": the core gave up waiting for its own node after the node had the
 * request, and its send log says such a send "pode ter sido entregue". Stored
 * as sent, nobody learns the customer got nothing; reported as failed, the
 * agent sends it again and the customer may get it twice.
 *
 * The bodies these rules were written from, all from production:
 *
 *   {"error":"node_error","message":"node unreachable: Post \"http://…/chat/send/document\": context deadline exceeded"}
 *   {"error":"node_error","message":"node unreachable: Post \"http://…/user/check\": context deadline exceeded"}
 *   {"error":"node_error","message":"failed to upload file: failed to execute request: Post \"https://media-….cdn.whatsapp.net/…\": …"}
 *   {"error":"node_error","message":"failed to check if users are on WhatsApp: failed to send usync query: …"}
 *   {"error":"node_error","message":"no session"}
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

    /** The request went out and its answer never came back. */
    private const ANSWER_LOST = ['deadline exceeded', 'timeout', 'timed out', 'unexpected eof', ': eof', 'connection reset'];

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

        return self::bodyLeavesItOpen($body, $response->status());
    }

    /**
     * The same question about a body alone — what a stored message still has.
     *
     * @param  array<string, mixed>  $body
     */
    public static function bodyLeavesItOpen(array $body, int $status = 0): bool
    {
        $said = mb_strtolower(implode(' ', array_filter([
            self::text($body, 'error'),
            self::text($body, 'message'),
        ])));

        foreach (self::BEFORE_SENDING as $marker) {
            if (str_contains($said, $marker)) {
                return false;
            }
        }

        foreach (self::ANSWER_LOST as $marker) {
            if (str_contains($said, $marker)) {
                return true;
            }
        }

        return in_array($status, [408, 504], true);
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
            upstreamCode: self::text($body, 'error'),
            status: $response->status(),
            context: $context,
        );
    }

    /** @param  array<string, mixed>  $body */
    private static function text(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
