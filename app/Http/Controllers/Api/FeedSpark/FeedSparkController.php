<?php

namespace App\Http\Controllers\Api\FeedSpark;

use App\Exceptions\Billing\InsufficientCreditException;
use App\Exceptions\FeedSparkException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FeedSparkTransfer;
use App\Services\Credits\CreditService;
use App\Services\FeedSpark\FeedSparkConfig;
use App\Services\FeedSpark\FeedSparkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Feed Spark from the dashboard: open it as yourself, see your Feed Spark
 * balance, and carry credit there from the workspace's prepaid balance.
 *
 * Feed Spark's own `error` sentence is never forwarded — its guide says it is
 * for developers — so every failure here is answered with our copy and a
 * stable `code`.
 */
class FeedSparkController extends Controller
{
    public function __construct(
        private readonly FeedSparkService $feedSpark,
        private readonly CreditService $credits,
    ) {}

    /**
     * Everything the Feed Spark page draws, in one call: the person's account
     * there, the workspace balance that pays for it, and their recent transfers.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenant = $user->tenant;
        $configured = FeedSparkConfig::configured();

        $account = null;
        $accountError = null;

        if ($configured) {
            try {
                $account = $this->feedSpark->account($user);
            } catch (FeedSparkException $e) {
                // The page still opens: "Open Feed Spark" may work even when
                // the balance read did not.
                $accountError = $this->codeFor($e);
                $this->logFailure('account', $e);
            }
        }

        $canViewBalance = $user->can('billing.view');

        $transfers = FeedSparkTransfer::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (FeedSparkTransfer $t) => [
                'id' => $t->id,
                'amount_cents' => $t->amount_cents,
                'status' => $t->status->value,
                'error_code' => $t->error_code,
                'created_at' => $t->created_at?->toIso8601String(),
                'completed_at' => $t->completed_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => [
                'configured' => $configured,
                'account' => $account === null ? null : [
                    'linked' => (bool) ($account['linked'] ?? false),
                    'status' => $account['status'] ?? null,
                    'billing' => $account['billing'] ?? null,
                    // Reais as Feed Spark reports them, turned into cents for
                    // the formatter. Null when Feed Spark has no rate set: no
                    // number is better than a wrong one.
                    'balance_cents' => isset($account['balanceBrl']) && is_numeric($account['balanceBrl'])
                        ? (int) round(((float) $account['balanceBrl']) * 100)
                        : null,
                ],
                'account_error' => $accountError,
                'currency' => FeedSparkConfig::CURRENCY,
                'can_transfer' => $user->can('billing.manage'),
                'wallet_currency_supported' => $this->feedSpark->canTransferFrom($user),
                'wallet' => $canViewBalance ? [
                    'balance_cents' => $this->credits->balanceCents($tenant),
                    'currency' => $this->credits->currencyFor($tenant),
                ] : null,
                'min_transfer_cents' => FeedSparkConfig::MIN_TRANSFER_CENTS,
                'max_transfer_cents' => FeedSparkConfig::MAX_TRANSFER_CENTS,
                'transfers' => $transfers,
            ],
        ]);
    }

    /**
     * A one-time link (2 minutes) that opens Feed Spark as this person. Made on
     * the click, never ahead of it.
     */
    public function link(Request $request): JsonResponse
    {
        try {
            $link = $this->feedSpark->openLink($request->user());
        } catch (FeedSparkException $e) {
            $this->logFailure('link', $e);

            return $this->failure($e);
        }

        return response()->json([
            'data' => [
                'url' => $link['url'] ?? null,
                'expires_at' => $link['expiresAt'] ?? null,
                'linked' => (bool) ($link['linked'] ?? false),
            ],
        ], 201);
    }

    /**
     * Carry credit from the workspace's prepaid balance to this person's Feed
     * Spark account. Debited here, delivered by a queued job.
     */
    public function transfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount_cents' => [
                'required',
                'integer',
                'min:'.FeedSparkConfig::MIN_TRANSFER_CENTS,
                'max:'.FeedSparkConfig::MAX_TRANSFER_CENTS,
            ],
        ]);

        $user = $request->user();

        if (! FeedSparkConfig::configured()) {
            return $this->failure(new FeedSparkException(FeedSparkException::UNCONFIGURED));
        }

        if (! $this->feedSpark->canTransferFrom($user)) {
            return response()->json([
                'message' => 'O Feed Spark só recebe crédito em reais, e o saldo deste workspace está em outra moeda.',
                'code' => 'feed_spark_currency_unsupported',
            ], 422);
        }

        try {
            $transfer = $this->feedSpark->transfer($user, (int) $validated['amount_cents']);
        } catch (InsufficientCreditException $e) {
            return response()->json([
                'message' => 'Seu saldo não cobre este valor. Recarregue para continuar.',
                'code' => 'insufficient_credit',
                'balance_cents' => $e->balanceCents,
                'required_cents' => $e->requiredCents,
                'shortfall_cents' => $e->shortfallCents(),
            ], 422);
        } catch (FeedSparkException $e) {
            $this->logFailure('transfer', $e);

            return $this->failure($e);
        }

        AuditLog::record(
            'feed_spark.transfer',
            "Sent {$transfer->amount_cents} cents to Feed Spark for user #{$user->id} ({$transfer->reference})",
        );

        return response()->json([
            'data' => [
                'id' => $transfer->id,
                'amount_cents' => $transfer->amount_cents,
                'status' => $transfer->fresh()->status->value,
                'created_at' => $transfer->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    private function codeFor(FeedSparkException $e): string
    {
        return match ($e->errorCode) {
            FeedSparkException::NOT_LINKED => 'feed_spark_not_linked',
            FeedSparkException::ACCOUNT_DISABLED => 'feed_spark_account_disabled',
            default => 'feed_spark_unavailable',
        };
    }

    private function failure(FeedSparkException $e): JsonResponse
    {
        return match ($this->codeFor($e)) {
            'feed_spark_not_linked' => response()->json([
                'message' => 'Abra o Feed Spark uma vez para criar sua conta antes de adicionar crédito.',
                'code' => 'feed_spark_not_linked',
            ], 422),
            'feed_spark_account_disabled' => response()->json([
                'message' => 'Sua conta no Feed Spark está desativada. Fale com o nosso suporte.',
                'code' => 'feed_spark_account_disabled',
            ], 409),
            default => response()->json([
                'message' => $e->errorCode === FeedSparkException::UNCONFIGURED
                    ? 'O Feed Spark ainda não está disponível.'
                    : 'Não foi possível falar com o Feed Spark agora. Tente novamente em instantes.',
                'code' => 'feed_spark_unavailable',
            ], $e->errorCode === FeedSparkException::UNCONFIGURED ? 503 : 502),
        };
    }

    private function logFailure(string $call, FeedSparkException $e): void
    {
        // Our own key refused is an operator problem, not a customer one.
        $level = $e->errorCode === FeedSparkException::UNAUTHORIZED ? 'error' : 'warning';

        Log::{$level}("Feed Spark {$call} failed", [
            'code' => $e->errorCode,
            'status' => $e->status,
            'error' => $e->upstreamMessage,
        ]);
    }
}
