<?php

namespace App\Services\Email\Ses;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Proves an HTTP POST really came from Amazon SNS.
 *
 * SNS signs every message with a certificate it publishes; the URL of that
 * certificate travels in the message itself, so the first check is that it
 * points at sns.<region>.amazonaws.com over https — otherwise anybody could
 * sign with their own certificate and name it. The certificate is cached for a
 * day per URL: SNS rotates rarely, and a fetch per event would be a request to
 * AWS for every e-mail opened.
 *
 * Then the topic must be ours. A valid SNS signature only proves "some SNS
 * topic sent this"; any AWS account can point a topic at a public URL.
 */
class SnsMessageVerifier
{
    private const NOTIFICATION_FIELDS = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];

    private const SUBSCRIPTION_FIELDS = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

    /** @param  array<string, mixed>  $message */
    public function verify(array $message): bool
    {
        $topic = SesConfig::snsTopicArn();

        if ($topic === null || ($message['TopicArn'] ?? null) !== $topic) {
            return false;
        }

        $certUrl = (string) ($message['SigningCertURL'] ?? '');

        if (! self::isAmazonCertUrl($certUrl)) {
            return false;
        }

        $signature = base64_decode((string) ($message['Signature'] ?? ''), true);

        if ($signature === false || $signature === '') {
            return false;
        }

        $certificate = $this->certificate($certUrl);

        if ($certificate === null) {
            return false;
        }

        $algorithm = ($message['SignatureVersion'] ?? '1') === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        return openssl_verify(self::stringToSign($message), $signature, $certificate, $algorithm) === 1;
    }

    public static function isAmazonCertUrl(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? null) === 'https'
            && preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', (string) ($parts['host'] ?? '')) === 1
            && str_ends_with((string) ($parts['path'] ?? ''), '.pem');
    }

    /** @param  array<string, mixed>  $message */
    public static function stringToSign(array $message): string
    {
        $fields = ($message['Type'] ?? '') === 'Notification' ? self::NOTIFICATION_FIELDS : self::SUBSCRIPTION_FIELDS;
        $out = '';

        foreach ($fields as $field) {
            if (! array_key_exists($field, $message)) {
                continue;
            }

            $out .= $field."\n".$message[$field]."\n";
        }

        return $out;
    }

    private function certificate(string $url): ?string
    {
        $pem = Cache::remember('sns-cert:'.sha1($url), 86400, function () use ($url) {
            $response = Http::timeout(5)->withoutRedirecting()->get($url);

            return $response->successful() ? $response->body() : '';
        });

        if ($pem === '' || openssl_x509_read($pem) === false) {
            Cache::forget('sns-cert:'.sha1($url));

            return null;
        }

        return $pem;
    }
}
