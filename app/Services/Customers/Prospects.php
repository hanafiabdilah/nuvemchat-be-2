<?php

namespace App\Services\Customers;

use App\Enums\Billing\InvoicePurpose;
use App\Enums\Billing\InvoiceStatus;
use App\Enums\Billing\SubscriptionStatus;
use App\Enums\Customer\ProspectStatus;
use App\Enums\Notification\NotificationType;
use App\Enums\Numbers\VirtualNumberStatus;
use App\Models\ProspectRecovery;
use App\Models\Tenant;
use App\Services\Notification\NotificationService;
use App\Support\CountedCustomers;
use Illuminate\Database\Eloquent\Builder;

/**
 * People who signed up and never activated a plan, and the attempt to win
 * them back.
 *
 * A prospect is read from what the workspace did, never from a flag: a day
 * old, not a courtesy, never paid for a plan, no plan giving access now, and
 * nothing else bought from us (a rented number is a customer who needs no
 * plan). The moment any of that changes they leave the list by themselves.
 *
 * The message is the platform's own notification (Back Office → Integrations →
 * Notifications, worded in Message Templates). Sent through Pingly it opens a
 * thread in the team's own inbox, which is where the conversation happens —
 * see ProspectInbox for the way back from the list to that thread.
 */
class Prospects
{
    /** How long somebody gets to activate a plan before we write to them. */
    public const AFTER_HOURS = 24;

    /**
     * Past this age the automatic message is not sent any more. It is what
     * keeps switching notifications back on after a week from writing to
     * everyone who signed up meanwhile.
     */
    public const MESSAGE_UNTIL_HOURS = 72;

    /** Workspace-local hours the automatic message goes out in. */
    private const SEND_FROM_HOUR = 8;

    private const SEND_UNTIL_HOUR = 20;

    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Everyone who still has not activated a plan, lost ones included.
     *
     * @return Builder<Tenant>
     */
    public function query(): Builder
    {
        $usable = array_map(
            fn (SubscriptionStatus $status) => $status->value,
            array_filter(SubscriptionStatus::cases(), fn (SubscriptionStatus $status) => $status->isUsable()),
        );

        return CountedCustomers::tenants()
            ->where('tenants.created_at', '<=', now()->subHours(self::AFTER_HOURS))
            ->whereDoesntHave('currentSubscription', fn ($q) => $q->whereIn('status', $usable))
            // Refunded counts as paid: they did activate, and then left.
            ->whereDoesntHave('invoices', fn ($q) => $this->planPaid($q, [InvoiceStatus::Paid, InvoiceStatus::Refunded]))
            ->whereDoesntHave('virtualNumbers', fn ($q) => $q->where('status', '!=', VirtualNumberStatus::Failed->value))
            ->whereDoesntHave('apiwaySubscriptions', fn ($q) => $q->live());
    }

    /** @return Builder<Tenant> Still worth an attempt. */
    public function open(): Builder
    {
        return $this->query()->whereDoesntHave(
            'prospectRecovery',
            fn ($q) => $q->where('status', ProspectStatus::Lost->value),
        );
    }

    /** @return Builder<Tenant> Somebody gave up on them. */
    public function lost(): Builder
    {
        return $this->query()->whereHas(
            'prospectRecovery',
            fn ($q) => $q->where('status', ProspectStatus::Lost->value),
        );
    }

    /**
     * We wrote to them or somebody talked to them, and a plan was paid for
     * after that.
     *
     * @return Builder<Tenant>
     */
    public function recovered(): Builder
    {
        return CountedCustomers::tenants()
            ->whereHas('prospectRecovery', fn ($q) => $q->where(fn ($q) => $q
                ->whereNotNull('messaged_at')
                ->orWhere('status', '!=', ProspectStatus::New->value)))
            ->whereHas('invoices', fn ($q) => $this->planPaid($q, [InvoiceStatus::Paid]));
    }

    public function isProspect(Tenant $tenant): bool
    {
        return $this->query()->whereKey($tenant->id)->exists();
    }

    /**
     * Prospects the automatic message is still owed to. The hour of the day is
     * not part of it — see isDaytimeFor().
     *
     * @return Builder<Tenant>
     */
    public function awaitingMessage(): Builder
    {
        return $this->open()
            ->where('tenants.created_at', '>', now()->subHours(self::MESSAGE_UNTIL_HOURS))
            // A number its owner never confirmed may be somebody else's.
            ->whereHas('user', fn ($q) => $q->whereNotNull('whatsapp_verified_at')->whereNotNull('whatsapp_number'))
            ->whereDoesntHave('prospectRecovery', fn ($q) => $q->where(fn ($q) => $q
                ->whereNotNull('messaged_at')
                ->orWhere('auto_message', false)
                // Somebody is already talking to them.
                ->orWhere('status', '!=', ProspectStatus::New->value)));
    }

    public function isDaytimeFor(Tenant $tenant): bool
    {
        $hour = now()->timezone($tenant->displayTimezone())->hour;

        return $hour >= self::SEND_FROM_HOUR && $hour < self::SEND_UNTIL_HOUR;
    }

    public function recoveryFor(Tenant $tenant): ProspectRecovery
    {
        return ProspectRecovery::firstOrCreate(['tenant_id' => $tenant->id]);
    }

    /**
     * The automatic message, once per person.
     *
     * Claimed before it is sent: two overlapping runs must not both write to
     * somebody. Given back only when nothing was queued (notifications off).
     */
    public function sendAutomatic(Tenant $tenant): bool
    {
        $recovery = $this->recoveryFor($tenant);

        $claimed = ProspectRecovery::query()
            ->whereKey($recovery->id)
            ->whereNull('messaged_at')
            ->update(['messaged_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        if ($this->deliver($tenant)) {
            return true;
        }

        ProspectRecovery::query()->whereKey($recovery->id)->update(['messaged_at' => null]);

        return false;
    }

    /** The same message, sent by a person from the list. */
    public function sendByHand(Tenant $tenant): bool
    {
        if (! $this->deliver($tenant)) {
            return false;
        }

        $this->recoveryFor($tenant)->update(['messaged_at' => now()]);

        return true;
    }

    private function deliver(Tenant $tenant): bool
    {
        $owner = $tenant->user;

        if ($owner === null || blank($owner->whatsapp_number)) {
            return false;
        }

        return $this->notifications->send(
            NotificationType::ProspectRecovery,
            $owner->whatsapp_number,
            ['name' => $owner->name],
            $owner->id,
            queued: true,
        );
    }

    /** @param  list<InvoiceStatus>  $statuses */
    private function planPaid($query, array $statuses): void
    {
        $query->where('purpose', InvoicePurpose::Subscription->value)
            ->whereIn('status', array_map(fn (InvoiceStatus $status) => $status->value, $statuses));
    }
}
