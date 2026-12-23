<?php

namespace App\Http\Controllers\Api\Email;

use App\Http\Controllers\Controller;
use App\Models\EmailSendingDomain;
use App\Services\Email\Ses\CampaignEmailBilling;
use App\Services\Email\Ses\EmailDomainException;
use App\Services\Email\Ses\EmailDomainService;
use App\Services\Email\Ses\SesConfig;
use App\Services\Email\Ses\SesRouting;
use Illuminate\Http\Request;

/**
 * Sender domains + what campaign e-mails cost this workspace.
 *
 * `summary` is read by the campaign wizard too (to say whether the mailbox can
 * send a campaign at all — only a verified domain can — and what it will cost), so it needs only `broadcasts.view`; adding
 * or removing a domain needs `email-domains.manage`.
 */
class EmailSendingController extends Controller
{
    public function __construct(
        private EmailDomainService $domains,
        private CampaignEmailBilling $billing,
    ) {}

    public function summary(Request $request)
    {
        $tenant = $request->user()->tenant;

        $connections = $tenant->connections()
            ->where('channel', \App\Enums\Connection\Channel::Email->value)
            ->get()
            ->map(fn ($connection) => [
                'id' => $connection->id,
                'name' => $connection->name,
                'address' => SesRouting::addressOf($connection),
                'route' => SesRouting::routeFor($connection),
            ])
            ->values();

        return response()->json([
            'data' => [
                'ses_available' => SesConfig::isActive(),
                'paused' => $tenant->email_sending_paused_at !== null,
                'paused_reason' => $tenant->email_sending_paused_reason,
                'usage' => $this->billing->summary($tenant),
                'domains' => $tenant->emailSendingDomains()->orderBy('domain')->get()->map(fn ($d) => $this->present($d))->values(),
                'connections' => $connections,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['domain' => ['required', 'string', 'max:253']]);

        try {
            $domain = $this->domains->add($request->user()->tenant, $data['domain']);
        } catch (EmailDomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        }

        return response()->json(['data' => $this->present($domain)], 201);
    }

    public function refresh(Request $request, int $id)
    {
        $domain = $this->find($request, $id);

        return response()->json(['data' => $this->present($this->domains->refresh($domain))]);
    }

    public function destroy(Request $request, int $id)
    {
        $domain = $this->find($request, $id);

        try {
            $this->domains->remove($domain);
        } catch (EmailDomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], 422);
        }

        return response()->json(['message' => 'Domain removed.']);
    }

    private function find(Request $request, int $id): EmailSendingDomain
    {
        return EmailSendingDomain::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(EmailSendingDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'status' => $domain->status,
            'records' => $domain->dnsRecords(),
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'last_checked_at' => $domain->last_checked_at?->toIso8601String(),
            'created_at' => $domain->created_at?->toIso8601String(),
        ];
    }
}
