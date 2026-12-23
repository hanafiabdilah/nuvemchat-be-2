<?php

namespace App\Services\Email\Ses;

use App\Enums\Billing\Quota;
use App\Enums\Credit\CreditTransactionType;
use App\Exceptions\Billing\InsufficientCreditException;
use App\Models\EmailUsagePeriod;
use App\Models\Tenant;
use App\Services\Billing\SubscriptionGate;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Who pays for each campaign e-mail that goes out through Amazon SES.
 *
 * In order: the plan's monthly allowance (`included_campaign_emails`), then
 * e-mails left over from a block already bought, then a new block debited from
 * the prepaid balance. Attachments are a second meter, per gigabyte, always
 * paid from the balance (CampaignEmailPricing). The decision is taken per e-mail, *before* it is sent,
 * under a per-workspace lock — two campaigns running at once must not both
 * take the last free e-mail, and nobody should be charged for a block twice.
 *
 * A send that then fails gives its unit back (release()), so the allowance and
 * the prepaid count measure e-mails that actually left.
 */
class CampaignEmailBilling
{
    public const INCLUDED = 'included';

    public const PAID = 'paid';

    public function __construct(
        private SubscriptionGate $gate,
        private CreditService $credits,
    ) {}

    /** The allowance's month, in the workspace's own calendar. */
    public function period(Tenant $tenant): string
    {
        return now()->setTimezone($tenant->displayTimezone())->format('Y-m');
    }

    /**
     * E-mails the plan includes each month. Absent means none (see the quota).
     * With billing enforcement off nothing is charged anywhere on the
     * platform, so every e-mail reads as included.
     */
    public function includedLimit(Tenant $tenant): ?int
    {
        if (! config('services.billing.enforce')) {
            return null;
        }

        return $this->gate->quota($tenant, Quota::IncludedCampaignEmails->value) ?? 0;
    }

    /**
     * Take one e-mail's worth of allowance or balance, plus its attachments.
     *
     * The e-mail and its attachment data are taken in the same transaction:
     * a balance that covers one but not the other leaves nothing debited.
     *
     * @throws InsufficientCreditException when a block has to be bought and the balance will not cover it
     * @throws PriceUnavailableException when the workspace's currency has no exchange rate
     */
    public function reserve(Tenant $tenant, ?int $broadcastId = null, int $attachmentBytes = 0): string
    {
        return Cache::lock("email-billing:{$tenant->id}", 15)->block(10, function () use ($tenant, $broadcastId, $attachmentBytes) {
            return DB::transaction(function () use ($tenant, $broadcastId, $attachmentBytes) {
                $usage = $this->usageRow($tenant);
                $limit = $this->includedLimit($tenant);

                /** @var Tenant $locked */
                $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

                $billing = $this->takeEmail($tenant, $locked, $usage, $limit, $broadcastId);

                if ($attachmentBytes > 0) {
                    $this->takeAttachmentData($tenant, $locked, $usage, $limit, $attachmentBytes, $broadcastId);
                }

                return $billing;
            });
        });
    }

    /** Give back what was taken for an e-mail that never left. */
    public function release(Tenant $tenant, string $billing, int $attachmentBytes = 0): void
    {
        Cache::lock("email-billing:{$tenant->id}", 15)->block(10, function () use ($tenant, $billing, $attachmentBytes) {
            DB::transaction(function () use ($tenant, $billing, $attachmentBytes) {
                $usage = $this->usageRow($tenant);

                if ($billing === self::INCLUDED) {
                    if ($usage->included_used > 0) {
                        $usage->decrement('included_used');
                    }
                } else {
                    if ($usage->paid_used > 0) {
                        $usage->decrement('paid_used');
                    }

                    Tenant::query()->whereKey($tenant->id)->increment('email_prepaid_remaining');
                }

                if ($attachmentBytes > 0) {
                    $usage->decrement('attachment_bytes', min($attachmentBytes, (int) $usage->attachment_bytes));

                    // Bytes were only taken from the prepaid data when
                    // anything is charged at all (see takeAttachmentData).
                    if ($this->includedLimit($tenant) !== null) {
                        Tenant::query()->whereKey($tenant->id)->increment('email_attachment_bytes_remaining', $attachmentBytes);
                    }
                }
            });
        });
    }

    private function takeEmail(Tenant $tenant, Tenant $locked, EmailUsagePeriod $usage, ?int $limit, ?int $broadcastId): string
    {
        if ($limit === null || $usage->included_used < $limit) {
            $usage->increment('included_used');

            return self::INCLUDED;
        }

        if ($locked->email_prepaid_remaining > 0) {
            Tenant::query()->whereKey($tenant->id)->decrement('email_prepaid_remaining');
            $usage->increment('paid_used');

            return self::PAID;
        }

        $price = CampaignEmailPricing::blockPriceFor($tenant);

        if ($price === null) {
            throw new PriceUnavailableException();
        }

        $block = (int) $locked->email_blocks_bought + 1;

        $this->credits->debit(
            $tenant,
            $price,
            CreditTransactionType::EmailSend,
            "email:block:{$tenant->id}:{$block}",
            sprintf('%s e-mails de campanha', number_format(CampaignEmailPricing::BLOCK_SIZE, 0, ',', '.')),
            array_filter([
                'block' => $block,
                'block_size' => CampaignEmailPricing::BLOCK_SIZE,
                'broadcast_id' => $broadcastId,
                'cost_usd_per_1000' => CampaignEmailPricing::costUsdPer1000(),
                'markup_pct' => CampaignEmailPricing::markupPct(),
            ], fn ($v) => $v !== null),
        );

        Tenant::query()->whereKey($tenant->id)->update([
            'email_blocks_bought' => $block,
            // The block's first e-mail is this one.
            'email_prepaid_remaining' => CampaignEmailPricing::BLOCK_SIZE - 1,
        ]);
        $usage->increment('paid_used');

        return self::PAID;
    }

    /**
     * The attachments' share: always paid, never from the plan's allowance —
     * the allowance counts e-mails, and AWS bills attachment volume on its
     * own meter. Taken from the gigabyte already bought, or a new one.
     */
    private function takeAttachmentData(Tenant $tenant, Tenant $locked, EmailUsagePeriod $usage, ?int $limit, int $bytes, ?int $broadcastId): void
    {
        $usage->increment('attachment_bytes', $bytes);

        // Billing not enforced: nothing is charged anywhere on the platform.
        if ($limit === null) {
            return;
        }

        $remaining = (int) $locked->email_attachment_bytes_remaining;

        if ($remaining >= $bytes) {
            Tenant::query()->whereKey($tenant->id)->decrement('email_attachment_bytes_remaining', $bytes);

            return;
        }

        $price = CampaignEmailPricing::dataBlockPriceFor($tenant);

        if ($price === null) {
            throw new PriceUnavailableException();
        }

        // One e-mail carries at most 25 MB, so this is one gigabyte in
        // practice; counted anyway, so no size can ever go out unpaid.
        $blocks = (int) ceil(($bytes - $remaining) / CampaignEmailPricing::DATA_BLOCK_BYTES);
        $first = (int) $locked->email_data_blocks_bought + 1;

        $this->credits->debit(
            $tenant,
            $price * $blocks,
            CreditTransactionType::EmailSend,
            "email:data:{$tenant->id}:{$first}",
            $blocks === 1 ? '1 GB de anexos de e-mail' : "{$blocks} GB de anexos de e-mail",
            array_filter([
                'data_block' => $first,
                'data_blocks' => $blocks,
                'data_block_bytes' => CampaignEmailPricing::DATA_BLOCK_BYTES,
                'broadcast_id' => $broadcastId,
                'attachment_cost_usd_per_gb' => CampaignEmailPricing::attachmentCostUsdPerGb(),
                'markup_pct' => CampaignEmailPricing::markupPct(),
            ], fn ($v) => $v !== null),
        );

        Tenant::query()->whereKey($tenant->id)->update([
            'email_data_blocks_bought' => $first + $blocks - 1,
            'email_attachment_bytes_remaining' => $remaining + $blocks * CampaignEmailPricing::DATA_BLOCK_BYTES - $bytes,
        ]);
    }

    /**
     * What the dashboard needs to explain the cost of a campaign before it is
     * started.
     *
     * @return array<string, mixed>
     */
    public function summary(Tenant $tenant): array
    {
        $tenant->refresh();
        $limit = $this->includedLimit($tenant);
        $used = (int) (EmailUsagePeriod::query()
            ->where('tenant_id', $tenant->id)
            ->where('period', $this->period($tenant))
            ->value('included_used') ?? 0);

        return [
            'period' => $this->period($tenant),
            'included_limit' => $limit,
            'included_used' => $used,
            'included_remaining' => $limit === null ? null : max(0, $limit - $used),
            'prepaid_remaining' => (int) $tenant->email_prepaid_remaining,
            'block_size' => CampaignEmailPricing::BLOCK_SIZE,
            'block_price_cents' => CampaignEmailPricing::blockPriceFor($tenant),
            // Attachments: billed per GB from the balance, whatever the plan.
            'attachments_charged' => $limit !== null,
            'attachment_prepaid_bytes' => (int) $tenant->email_attachment_bytes_remaining,
            'data_block_bytes' => CampaignEmailPricing::DATA_BLOCK_BYTES,
            'data_block_price_cents' => CampaignEmailPricing::dataBlockPriceFor($tenant),
            'currency' => $tenant->currency(),
            'balance_cents' => $this->credits->balanceCents($tenant),
        ];
    }

    private function usageRow(Tenant $tenant): EmailUsagePeriod
    {
        $period = $this->period($tenant);

        EmailUsagePeriod::query()->firstOrCreate(['tenant_id' => $tenant->id, 'period' => $period]);

        return EmailUsagePeriod::query()
            ->where('tenant_id', $tenant->id)
            ->where('period', $period)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
