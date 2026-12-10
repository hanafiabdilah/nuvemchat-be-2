<?php

namespace App\Services\FeedSpark;

use App\Enums\Credit\CreditTransactionType;
use App\Enums\FeedSpark\FeedSparkTransferStatus;
use App\Exceptions\Billing\InsufficientCreditException;
use App\Exceptions\FeedSparkException;
use App\Jobs\SendFeedSparkTransfer;
use App\Models\FeedSparkTransfer;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pingly as a Feed Spark partner.
 *
 * One Feed Spark account per *person*, not per workspace: the `externalId` is
 * the Pingly user id, so two agents of the same workspace have two accounts,
 * each with its own brands and library. The money is the workspace's — a
 * transfer debits the shared prepaid balance and credits the account of the
 * person who asked for it.
 *
 * The order is the one Feed Spark's guide prescribes, and every step of it is
 * load-bearing:
 * 1. the account must exist (checked first, so the common mistake costs no
 *    debit-and-reversal on the statement);
 * 2. the debit and the transfer row are written together;
 * 3. the call to Feed Spark happens in a job, never in the request;
 * 4. a refusal (4xx) gives the debit back; a timeout or 5xx is repeated with
 *    the same reference until it is answered — the credit may already be in.
 */
class FeedSparkService
{
    public function __construct(
        private readonly FeedSparkClient $client,
        private readonly CreditService $credits,
    ) {}

    /** The person's id on Feed Spark's side. Never the e-mail: e-mails change. */
    public function externalIdFor(User $user): string
    {
        return (string) $user->id;
    }

    /** Feed Spark speaks Portuguese and English; everyone else reads English. */
    public function localeFor(User $user): string
    {
        return str_starts_with(strtolower($user->localeCode() ?? ''), 'pt') ? 'pt-BR' : 'en';
    }

    /**
     * @return array{url: string, expiresAt: string, linked: bool}
     */
    public function openLink(User $user): array
    {
        return $this->client->link(
            $this->externalIdFor($user),
            $user->name,
            $user->email,
            $user->tenant_id !== null ? (string) $user->tenant_id : null,
            $this->localeFor($user),
        );
    }

    /**
     * @return array{linked: bool, status?: string, billing?: string, balanceBrl?: float|int|null}
     */
    public function account(User $user): array
    {
        return $this->client->account($this->externalIdFor($user));
    }

    /** Whether this workspace's balance can pay Feed Spark, which only takes reais. */
    public function canTransferFrom(User $user): bool
    {
        return $user->tenant !== null
            && $this->credits->currencyFor($user->tenant) === FeedSparkConfig::CURRENCY;
    }

    /**
     * Debit the workspace and queue the credit to this person's Feed Spark account.
     *
     * @throws FeedSparkException when Feed Spark is not set up, the person has
     *                            no account yet, or the account is disabled
     * @throws InsufficientCreditException
     */
    public function transfer(User $user, int $amountCents): FeedSparkTransfer
    {
        $tenant = $user->tenant;
        $externalId = $this->externalIdFor($user);

        $account = $this->client->account($externalId);

        if (! ($account['linked'] ?? false)) {
            throw new FeedSparkException(FeedSparkException::NOT_LINKED, 404);
        }

        if (($account['status'] ?? 'active') !== 'active') {
            throw new FeedSparkException(FeedSparkException::ACCOUNT_DISABLED, 409);
        }

        $transfer = DB::transaction(function () use ($tenant, $user, $externalId, $amountCents) {
            $transfer = FeedSparkTransfer::create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'external_id' => $externalId,
                'amount_cents' => $amountCents,
                'reference' => 'pingly-fs-'.strtolower((string) Str::ulid()),
                'status' => FeedSparkTransferStatus::Pending,
            ]);

            // Inside the same transaction: a transfer row with no debit behind
            // it would be credit given away, and a debit with no row would be
            // money nobody is delivering.
            $this->credits->debit(
                $tenant,
                $amountCents,
                CreditTransactionType::Purchase,
                $transfer->ledgerReference(),
                "Crédito Feed Spark — {$user->name}",
                ['feed_spark_transfer_id' => $transfer->id, 'user_id' => $user->id],
            );

            return $transfer;
        });

        SendFeedSparkTransfer::dispatch($transfer->id)->afterCommit();

        return $transfer;
    }

    /**
     * One delivery attempt. Returns true when the transfer reached a final
     * state (completed or reversed), false when it has to be tried again.
     */
    public function deliver(FeedSparkTransfer $transfer): bool
    {
        if ($transfer->status !== FeedSparkTransferStatus::Pending) {
            return true;
        }

        // Two attempts in flight (the job's own retry and the sweep) would both
        // be safe — Feed Spark de-duplicates on the reference — but one of them
        // reversing while the other completes would not be.
        $lock = Cache::lock("feed-spark-transfer:{$transfer->id}", 60);

        if (! $lock->get()) {
            return false;
        }

        try {
            $transfer->refresh();

            if ($transfer->status !== FeedSparkTransferStatus::Pending) {
                return true;
            }

            $transfer->forceFill([
                'attempts' => $transfer->attempts + 1,
                'last_attempt_at' => now(),
            ])->save();

            try {
                $result = $this->client->transfer($transfer->external_id, $transfer->amount_cents, $transfer->reference);
            } catch (FeedSparkException $e) {
                if (! $e->isRefusal()) {
                    // Timeout, 5xx, 429 or no key: the credit may already be
                    // there. Never give the money back on this branch.
                    Log::warning('Feed Spark transfer not confirmed, will retry with the same reference', [
                        'feed_spark_transfer_id' => $transfer->id,
                        'reference' => $transfer->reference,
                        'code' => $e->errorCode,
                        'status' => $e->status,
                        'error' => $e->upstreamMessage,
                    ]);

                    $transfer->forceFill(['error_code' => $e->errorCode])->save();

                    return false;
                }

                $this->reverse($transfer, $e);

                return true;
            }

            $transfer->forceFill([
                'status' => FeedSparkTransferStatus::Completed,
                'feed_spark_transfer_id' => $result['transfer']['id'] ?? null,
                'error_code' => null,
                'completed_at' => now(),
            ])->save();

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Feed Spark refused: nothing was credited there, so the debit comes back. */
    private function reverse(FeedSparkTransfer $transfer, FeedSparkException $e): void
    {
        Log::warning('Feed Spark refused the transfer, debit given back', [
            'feed_spark_transfer_id' => $transfer->id,
            'reference' => $transfer->reference,
            'code' => $e->errorCode,
            'status' => $e->status,
            'error' => $e->upstreamMessage,
        ]);

        DB::transaction(function () use ($transfer, $e) {
            $this->credits->reverseByReference(
                $transfer->tenant,
                $transfer->ledgerReference(),
                'Devolução — crédito Feed Spark não entregue',
                ['feed_spark_transfer_id' => $transfer->id, 'code' => $e->errorCode],
            );

            $transfer->forceFill([
                'status' => FeedSparkTransferStatus::Reversed,
                'error_code' => $e->errorCode,
                'completed_at' => now(),
            ])->save();
        });
    }
}
