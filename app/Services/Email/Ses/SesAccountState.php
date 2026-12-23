<?php

namespace App\Services\Email\Ses;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The account's quota, read from SES at most every ten minutes.
 *
 * Every workspace shares one SES account, so its per-second rate and its
 * 24-hour quota are platform ceilings, not per-campaign ones. A failed read is
 * not an outage — sends still go out, at a conservative one per second, and
 * SES itself refuses anything past the real limit.
 */
class SesAccountState
{
    private const CACHE_KEY = 'ses:account-state';

    public function __construct(private SesGateway $gateway) {}

    /** @return array<string, mixed>|null */
    public function get(bool $fresh = false): ?array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, 600, function () {
            try {
                return $this->gateway->account();
            } catch (\Throwable $e) {
                Log::warning('SES: could not read the account state', ['error' => $e->getMessage()]);

                return null;
            }
        });
    }

    public function maxPerSecond(): int
    {
        return max(1, (int) floor((float) ($this->get()['max_send_rate'] ?? 1)));
    }

    /** Within 2% of the 24-hour quota: stop handing SES more until it rolls. */
    public function dailyQuotaExhausted(): bool
    {
        $state = $this->get();
        $max = (float) ($state['max_24_hour_send'] ?? 0);

        // -1 is SES's "unlimited"; 0 means we could not tell.
        if ($max <= 0) {
            return false;
        }

        return (float) ($state['sent_last_24_hours'] ?? 0) >= $max * 0.98;
    }

    /**
     * Wait for a slot inside the account's per-second rate, shared by every
     * worker. Gives up after a few seconds so a job never sits in a worker
     * slot waiting — the caller puts the recipient back and comes back later.
     */
    public function waitForSlot(): void
    {
        $max = $this->maxPerSecond();
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $key = 'ses:send-slot:'.time();
            Cache::add($key, 0, 5);

            if ((int) Cache::increment($key) <= $max) {
                return;
            }

            usleep(200_000);
        }

        throw CampaignHalt::busy();
    }
}
