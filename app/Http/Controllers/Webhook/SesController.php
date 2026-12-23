<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\Email\Ses\SesEventProcessor;
use App\Services\Email\Ses\SnsMessageVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Amazon SES events, delivered by the SNS topic of the platform's
 * configuration set (Back Office → Integrations → Amazon SES → Set up events).
 *
 * SNS posts JSON with a text/plain content type, so the body is read raw.
 * Nothing is processed before the signature and the topic check pass.
 */
class SesController extends Controller
{
    public function handle(Request $request, SnsMessageVerifier $verifier, SesEventProcessor $processor)
    {
        $message = json_decode($request->getContent(), true);

        if (! is_array($message) || ! $verifier->verify($message)) {
            Log::warning('SES webhook: unverified SNS message refused', [
                'type' => is_array($message) ? ($message['Type'] ?? null) : null,
                'topic' => is_array($message) ? ($message['TopicArn'] ?? null) : null,
            ]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        // SNS retries until it gets a 2xx; the same delivery is applied once.
        if (! Cache::add('sns-message:'.($message['MessageId'] ?? ''), 1, now()->addDays(2))) {
            return response()->noContent(200);
        }

        switch ($message['Type'] ?? null) {
            case 'SubscriptionConfirmation':
                $url = (string) ($message['SubscribeURL'] ?? '');
                $host = (string) parse_url($url, PHP_URL_HOST);

                if (str_starts_with($url, 'https://') && preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', $host) === 1) {
                    Http::timeout(10)->get($url);
                    Log::info('SES webhook: SNS subscription confirmed', ['topic' => $message['TopicArn'] ?? null]);
                }
                break;

            case 'Notification':
                $event = json_decode((string) ($message['Message'] ?? ''), true);

                if (is_array($event)) {
                    $processor->handle($event);
                }
                break;

            default:
                Log::info('SES webhook: SNS message ignored', ['type' => $message['Type'] ?? null]);
        }

        return response()->noContent(200);
    }
}
