<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\Billing\InvoicePurpose;
use App\Enums\Billing\InvoiceStatus;
use App\Enums\Customer\ProspectStatus;
use App\Enums\Notification\NotificationType;
use App\Http\Controllers\Api\Admin\Concerns\AdminListing;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\WhatsappMessageLog;
use App\Services\Customers\ProspectInbox;
use App\Services\Customers\Prospects;
use App\Services\Notification\NotificationConfig;
use App\Services\Notification\NotificationProviderFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Back Office: people who signed up and never activated a plan, who is
 * following them up, and how it went. The conversation itself happens in the
 * team's Pingly inbox — this only links to it.
 */
class AdminProspectController extends Controller
{
    use AdminListing;

    public function __construct(
        private readonly Prospects $prospects,
        private readonly ProspectInbox $inbox,
    ) {}

    /**
     * - tab: open|recovered|lost
     * - status: new|contacted (inside "open")
     * - admin_id: who is following them up; "none" = nobody yet
     * - search: owner name, e-mail or WhatsApp
     * - dir: by sign-up date, newest first by default
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tab' => ['sometimes', Rule::in(['open', 'recovered', 'lost'])],
            'status' => ['sometimes', 'nullable', Rule::in([ProspectStatus::New->value, ProspectStatus::Contacted->value])],
            'admin_id' => ['sometimes', 'nullable', 'string', 'max:20'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = match ($validated['tab'] ?? 'open') {
            'recovered' => $this->prospects->recovered(),
            'lost' => $this->prospects->lost(),
            default => $this->prospects->open(),
        };

        $search = trim((string) ($validated['search'] ?? ''));
        $digits = preg_replace('/\D+/', '', $search);
        $status = $validated['status'] ?? null;
        $adminId = $validated['admin_id'] ?? null;

        $page = $query
            ->with(['user', 'prospectRecovery.admin:id,name', 'currentSubscription.plan:id,name'])
            ->when($search !== '', fn ($q) => $q->whereHas('user', fn ($u) => $u->where(fn ($u) => $u
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->when($digits !== '', fn ($u) => $u->orWhere('whatsapp_number', 'like', "%{$digits}%")))))
            // Somebody nobody touched has no row yet, and is new.
            ->when($status === ProspectStatus::New->value, fn ($q) => $q->whereDoesntHave(
                'prospectRecovery', fn ($r) => $r->where('status', '!=', ProspectStatus::New->value),
            ))
            ->when($status === ProspectStatus::Contacted->value, fn ($q) => $q->whereHas(
                'prospectRecovery', fn ($r) => $r->where('status', ProspectStatus::Contacted->value),
            ))
            ->when($adminId === 'none', fn ($q) => $q->whereDoesntHave('prospectRecovery', fn ($r) => $r->whereNotNull('admin_id')))
            ->when($adminId && $adminId !== 'none', fn ($q) => $q->whereHas('prospectRecovery', fn ($r) => $r->where('admin_id', (int) $adminId)))
            ->orderBy('tenants.id', $this->direction($request))
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        return response()->json([
            'data' => $this->rows(collect($page->items())),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** The tab counts, who can be put in charge, and whether the message goes out. */
    public function summary(NotificationProviderFactory $providers): JsonResponse
    {
        $connection = $this->inbox->connection();

        return response()->json([
            'data' => [
                'counts' => [
                    'open' => $this->prospects->open()->count(),
                    'recovered' => $this->prospects->recovered()->count(),
                    'lost' => $this->prospects->lost()->count(),
                ],
                'admins' => Admin::query()->orderBy('name')->get(['id', 'name']),
                'message' => [
                    'enabled' => $this->messageEnabled(),
                    'configured' => $providers->make()->isConfigured(),
                    'after_hours' => Prospects::AFTER_HOURS,
                    // The inbox the thread opens in. Null = not this Pingly.
                    'connection' => $connection ? ['name' => $connection->name, 'status' => $connection->status->value] : null,
                ],
            ],
        ]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::enum(ProspectStatus::class)],
            'admin_id' => ['sometimes', 'nullable', 'integer', 'exists:admins,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $recovery = $this->prospects->recoveryFor($tenant);
        $recovery->fill($validated);
        $changed = array_keys($recovery->getDirty());
        $recovery->save();

        if ($changed !== []) {
            AuditLog::record('prospects.update', "Updated the follow-up of prospect #{$tenant->id}", [
                'tenant_id' => $tenant->id,
                'changed' => $changed,
                'status' => $recovery->status->value,
            ]);
        }

        return response()->json(['data' => $this->row($tenant)]);
    }

    /**
     * Send the recovery message now. Whoever presses it is talking to this
     * person from here on, unless somebody already was.
     */
    public function message(Request $request, Tenant $tenant, NotificationProviderFactory $providers): JsonResponse
    {
        if (! $this->prospects->isProspect($tenant)) {
            return $this->refuse('not_a_prospect', __('This customer already activated a plan.'));
        }

        if (blank($tenant->user?->whatsapp_number)) {
            return $this->refuse('no_whatsapp_number', __('This customer has no WhatsApp number.'));
        }

        if (! $this->messageEnabled() || ! $providers->make()->isConfigured()) {
            return $this->refuse('notifications_off', __('The recovery message is turned off. Turn it on in Integrations › Notifications.'));
        }

        $recovery = $this->prospects->recoveryFor($tenant);

        // A second click, or a second admin: the same words twice in a day.
        if ($recovery->messaged_at?->gt(now()->subDay()) && $this->deliveries(collect([$tenant]))->get($tenant->user_id)?->status !== WhatsappMessageLog::STATUS_FAILED) {
            return $this->refuse('already_messaged', __('This person already got the message in the last 24 hours.'), 409);
        }

        if (! $this->prospects->sendByHand($tenant)) {
            return $this->refuse('not_sent', __('The message could not be sent.'));
        }

        $recovery->refresh()->update([
            'status' => ProspectStatus::Contacted,
            'admin_id' => $recovery->admin_id ?? $request->user()->id,
        ]);

        AuditLog::record('prospects.message', "Sent the recovery message to prospect #{$tenant->id}", ['tenant_id' => $tenant->id]);

        return response()->json(['data' => $this->row($tenant)]);
    }

    private function messageEnabled(): bool
    {
        return NotificationConfig::enabled() && NotificationConfig::eventEnabled(NotificationType::ProspectRecovery);
    }

    private function refuse(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }

    /** @return array<string, mixed> */
    private function row(Tenant $tenant): array
    {
        return $this->rows(collect([
            $tenant->fresh(['user', 'prospectRecovery.admin:id,name', 'currentSubscription.plan:id,name']),
        ]))[0];
    }

    /**
     * @param  Collection<int, Tenant>  $tenants
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $tenants): array
    {
        $threads = $this->inbox->threadsFor($tenants->map(fn (Tenant $tenant) => $tenant->user?->whatsapp_number));
        $deliveries = $this->deliveries($tenants);

        $paidAt = Invoice::query()
            ->whereIn('tenant_id', $tenants->pluck('id'))
            ->where('purpose', InvoicePurpose::Subscription->value)
            ->where('status', InvoiceStatus::Paid->value)
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, MIN(paid_at) as paid_at')
            ->toBase()
            ->pluck('paid_at', 'tenant_id');

        return $tenants->map(function (Tenant $tenant) use ($threads, $deliveries, $paidAt) {
            $recovery = $tenant->prospectRecovery;
            $thread = $threads[$tenant->user?->whatsapp_number ?? ''] ?? null;
            $delivery = $recovery?->messaged_at ? $deliveries->get($tenant->user_id) : null;
            $repliedAt = $thread['replied_at'] ?? null;

            return [
                'id' => $tenant->id,
                'market_code' => $tenant->market_code,
                'owner' => [
                    'name' => $tenant->user?->name,
                    'email' => $tenant->user?->email,
                    'whatsapp_number' => $tenant->user?->whatsapp_number,
                    'whatsapp_verified' => $tenant->user?->whatsapp_verified_at !== null,
                ],
                'created_at' => $tenant->created_at,
                'status' => ($recovery?->status ?? ProspectStatus::New)->value,
                'admin' => $recovery?->admin ? ['id' => $recovery->admin->id, 'name' => $recovery->admin->name] : null,
                'note' => $recovery?->note,
                'message' => $recovery?->messaged_at ? [
                    'at' => $recovery->messaged_at,
                    // sent | failed, or null while it waits in the queue.
                    'status' => $delivery?->created_at?->gte($recovery->messaged_at->copy()->subMinute()) ? $delivery->status : null,
                ] : null,
                'conversation_url' => $thread['url'] ?? null,
                'replied_at' => $repliedAt ? Carbon::parse($repliedAt) : null,
                // What they bought, once they did.
                'plan_name' => $tenant->currentSubscription?->plan?->name,
                'activated_at' => isset($paidAt[$tenant->id]) ? Carbon::parse($paidAt[$tenant->id]) : null,
            ];
        })->values()->all();
    }

    /**
     * The last recovery message to each owner, from the delivery log.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @return Collection<int, WhatsappMessageLog> keyed by user id
     */
    private function deliveries(Collection $tenants): Collection
    {
        return WhatsappMessageLog::query()
            ->whereIn('user_id', $tenants->pluck('user_id')->filter())
            ->where('type', NotificationType::ProspectRecovery->logType())
            ->orderBy('id')
            ->get(['id', 'user_id', 'status', 'created_at'])
            ->keyBy('user_id');
    }
}
