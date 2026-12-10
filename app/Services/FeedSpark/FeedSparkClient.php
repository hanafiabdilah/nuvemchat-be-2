<?php

namespace App\Services\FeedSpark;

use App\Exceptions\FeedSparkException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Feed Spark partner API: three server-to-server calls.
 *
 * - `POST /links` — a one-time URL (2 minutes) that opens Feed Spark as a person.
 * - `POST /transfers` — credit, in reais, that we already debited from the
 *   workspace's balance. Idempotent on `reference`.
 * - `GET /accounts/{externalId}` — whether the person has an account, and its balance.
 *
 * Every failure becomes a FeedSparkException carrying Feed Spark's `code`; the
 * developer sentence stays in the exception for the log.
 */
class FeedSparkClient
{
    private function http(): PendingRequest
    {
        $key = FeedSparkConfig::apiKey();

        if ($key === null) {
            throw new FeedSparkException(FeedSparkException::UNCONFIGURED);
        }

        return Http::baseUrl(FeedSparkConfig::baseUrl())
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /**
     * @return array{url: string, expiresAt: string, linked: bool}
     */
    public function link(string $externalId, string $name, string $email, ?string $tenantId = null, ?string $locale = null): array
    {
        return $this->decode(fn () => $this->http()->post('/links', array_filter([
            'externalId' => $externalId,
            'tenantId' => $tenantId,
            'name' => mb_substr($name, 0, 100),
            'email' => $email,
            'locale' => $locale,
        ], fn ($value) => $value !== null && $value !== '')));
    }

    /**
     * @return array{linked: bool, status?: string, billing?: string, balanceBrl?: float|int|null}
     */
    public function account(string $externalId): array
    {
        return $this->decode(fn () => $this->http()->get('/accounts/'.rawurlencode($externalId)));
    }

    /**
     * @return array{transfer: array<string, mixed>, balanceBrl: float|int|null}
     */
    public function transfer(string $externalId, int $amountCents, string $reference): array
    {
        return $this->decode(fn () => $this->http()->post('/transfers', [
            'externalId' => $externalId,
            // Reais with two decimals, built from the integer: a float that has
            // been through arithmetic can carry a third decimal Feed Spark refuses.
            'amountBrl' => round($amountCents / 100, 2),
            'reference' => $reference,
        ]));
    }

    /**
     * @param  callable(): Response  $call
     */
    private function decode(callable $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new FeedSparkException(FeedSparkException::UNREACHABLE, 0, $e->getMessage(), $e);
        }

        if ($response->successful()) {
            return (array) $response->json();
        }

        $body = (array) ($response->json() ?? []);

        throw new FeedSparkException(
            (string) ($body['code'] ?? ($response->serverError() ? 'server_error' : 'http_'.$response->status())),
            $response->status(),
            isset($body['error']) ? (string) $body['error'] : mb_substr($response->body(), 0, 300),
        );
    }
}
