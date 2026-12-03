<?php

namespace App\Http\Controllers\Api;

use App\Enums\Insights\Outcome;
use App\Http\Controllers\Concerns\ChoosesWorkspaceAiKey;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InsightAudit;
use App\Models\InsightAuditConversation;
use App\Models\InsightReport;
use App\Models\InsightSetting;
use App\Models\Tenant;
use App\Services\Insights\InsightAnalyst;
use App\Services\Insights\InsightAuditService;
use App\Services\Insights\InsightReports;
use App\Services\Insights\InsightSummaryWriter;
use App\Services\Statistics\StatsScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * AI reports on the workspace's conversations (App\Services\Insights).
 *
 * The numbers come from SQL over what the analyst stored; the only AI call
 * made from here is the written summary, which a person asks for by pressing
 * a button and which is stored so it is never paid for twice. Reading the
 * conversations themselves happens in the background, when each one is
 * resolved.
 */
class InsightController extends Controller
{
    use ChoosesWorkspaceAiKey;

    public function __construct(
        private readonly InsightAnalyst $analyst,
    ) {}

    // ───────────────────────────── Settings ─────────────────────────────

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsPayload($request->user()->tenant)]);
    }

    /**
     * Switch the reports on or off and describe the business.
     *
     * Switching on needs a key first: a switch that is on and does nothing
     * would be read as a quiet month.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'business_description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'average_ticket_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'sale_definition' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'service_standards' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $tenant = $request->user()->tenant;
        $setting = InsightSetting::firstOrNew(['tenant_id' => $tenant->id]);

        if (($validated['enabled'] ?? false) && ! $setting->hasKey()) {
            throw ValidationException::withMessages([
                'enabled' => __('insights.key_missing'),
            ]);
        }

        $description = array_key_exists('business_description', $validated)
            ? $validated['business_description']
            : $setting->business_description;

        if (($validated['enabled'] ?? $setting->enabled) && blank(trim((string) $description))) {
            throw ValidationException::withMessages([
                'business_description' => __('insights.enable_needs_business'),
            ]);
        }

        if (array_key_exists('enabled', $validated) && $validated['enabled'] && ! $setting->enabled) {
            $setting->enabled_at = now();
        }

        $setting->fill($validated);
        $setting->save();

        return response()->json(['data' => $this->settingsPayload($tenant)]);
    }

    public function keySettings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->keyPayload($request->user()->tenant)]);
    }

    public function updateKeySettings(Request $request): JsonResponse
    {
        $validated = $request->validate($this->aiKeyRules());
        $tenant = $request->user()->tenant;

        $credential = $this->resolveAiKeyCredential($tenant, $validated, 'AI reports key');
        $this->analyst->configure($tenant, $credential, trim($validated['model']));

        return response()->json(['data' => $this->keyPayload($tenant)]);
    }

    /** @return array<string, mixed> */
    private function settingsPayload(Tenant $tenant): array
    {
        $setting = $this->analyst->settingFor($tenant);
        $hasKey = (bool) $setting?->hasKey() && $setting->providerCredential !== null;

        return [
            'available' => InsightAnalyst::available(),
            'enabled' => (bool) $setting?->enabled,
            'enabled_at' => $setting?->enabled_at?->toIso8601String(),
            'key_configured' => $hasKey,
            'mode' => $hasKey ? ($setting->isRented() ? 'rented' : 'own') : null,
            'provider' => $hasKey ? $setting->providerCredential->provider : null,
            'model' => $hasKey ? $setting->model : null,
            'currency' => $tenant->currency(),
            // The clock every period of "Analisar agora" is read in.
            'timezone' => $tenant->displayTimezone(),
            'limits' => [
                'max_conversations' => (int) config('insights.max_conversations', 300),
                'max_days' => (int) config('insights.max_days', 31),
            ],
            'business' => [
                'description' => $setting?->business_description,
                'average_ticket_cents' => $setting?->average_ticket_cents,
                'sale_definition' => $setting?->sale_definition,
                'service_standards' => $setting?->service_standards,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function keyPayload(Tenant $tenant): array
    {
        $tenant->unsetRelation('aiHubTenant');
        $setting = $this->analyst->settingFor($tenant);

        return $this->aiKeyChoicePayload(
            $tenant,
            (bool) $setting?->hasKey(),
            $setting?->providerCredential,
            $setting?->model,
            InsightAnalyst::DEFAULT_MODEL,
        );
    }

    // ─────────────────────────── Analisar agora ───────────────────────────

    /**
     * What a run would read and cost. Nothing is spent here — the brief's one
     * hard rule about money: the person sees the number before pressing Start.
     */
    public function auditPreview(Request $request, InsightAuditService $audits): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $audits->preview($user, $audits->criteria($user, $request->all()))]);
    }

    public function auditStart(Request $request, InsightAuditService $audits): JsonResponse
    {
        $user = $request->user();
        $audit = $audits->start($user, $audits->criteria($user, $request->all()));

        return response()->json(['data' => $this->auditSummary($audit->refresh())], 201);
    }

    /** Past runs: period, when, status, real cost — reopening one costs nothing. */
    public function audits(Request $request): JsonResponse
    {
        $audits = InsightAudit::where('tenant_id', $request->user()->tenant_id)
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        return response()->json(['data' => $audits->map(fn (InsightAudit $audit) => $this->auditSummary($audit))->values()]);
    }

    public function audit(Request $request, int $id): JsonResponse
    {
        $audit = InsightAudit::where('tenant_id', $request->user()->tenant_id)->with('user:id,name')->findOrFail($id);

        $rows = InsightAuditConversation::where('insight_audit_id', $audit->id)->get(['conversation_id', 'status', 'error']);

        // Names for every conversation the report can cite, so a link reads
        // "Ana Souza" rather than "#4812". Only the ones this person may read.
        $conversations = Conversation::query()
            ->readableBy($request->user())
            ->whereIn('conversations.id', $rows->pluck('conversation_id'))
            ->with(['contact:id,name', 'connection:id,name,channel'])
            ->get(['conversations.id', 'conversations.contact_id', 'conversations.connection_id', 'conversations.status'])
            ->mapWithKeys(fn (Conversation $conversation) => [$conversation->id => [
                'contact' => $conversation->contact?->name,
                'connection' => $conversation->connection?->name,
                'channel' => $conversation->connection?->channel?->value,
                'status' => $conversation->status?->value,
            ]]);

        return response()->json(['data' => $this->auditSummary($audit) + [
            'metrics' => $audit->metrics,
            'totals' => $audit->totals,
            'report' => $audit->report,
            'conversations' => $conversations,
        ]]);
    }

    public function auditCancel(Request $request, int $id, InsightAuditService $audits): JsonResponse
    {
        $audit = InsightAudit::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
        $audits->cancel($audit);

        return response()->json(['data' => $this->auditSummary($audit->refresh())]);
    }

    /** @return array<string, mixed> */
    private function auditSummary(InsightAudit $audit): array
    {
        return [
            'id' => $audit->id,
            'status' => $audit->status,
            'period_from' => $audit->period_from?->copy()->setTimezone($audit->timezone)->format('Y-m-d\TH:i'),
            'period_to' => $audit->period_to?->copy()->setTimezone($audit->timezone)->format('Y-m-d\TH:i'),
            'timezone' => $audit->timezone,
            'filters' => $audit->filters ?? [],
            'to_read' => $audit->to_read,
            'done' => $audit->done,
            'reused' => $audit->reused,
            'failed' => $audit->failed,
            'cost_usd' => $audit->cost_usd,
            'tokens' => [
                'input' => $audit->input_tokens,
                'cached_input' => $audit->cached_input_tokens,
                'output' => $audit->output_tokens,
            ],
            'error' => $audit->error,
            'created_by' => $audit->user?->name,
            'created_at' => $audit->created_at?->toIso8601String(),
            'finished_at' => $audit->finished_at?->toIso8601String(),
        ];
    }

    // ───────────────────────────── Reports ──────────────────────────────

    public function overview(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports($request)->overview()]);
    }

    public function agent(Request $request, int $userId): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        abort_unless(\App\Models\User::whereKey($userId)->where('tenant_id', $tenantId)->exists(), 404);

        return response()->json(['data' => $this->reports($request)->agent($userId)]);
    }

    public function opportunities(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => ['nullable', Rule::in([Outcome::Lost->value, Outcome::Open->value, Outcome::Won->value])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->reports($request)->opportunities(
            $validated['outcome'] ?? Outcome::Lost->value,
            (int) ($validated['page'] ?? 1),
        );

        return response()->json($result);
    }

    public function contact(Request $request, int $contactId): JsonResponse
    {
        $user = $request->user();
        $contact = Contact::where('tenant_id', $user->tenant_id)->findOrFail($contactId);

        return response()->json(['data' => InsightReports::contactProfile($contact, $user)]);
    }

    public function summaries(Request $request): JsonResponse
    {
        $reports = InsightReport::where('tenant_id', $request->user()->tenant_id)
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return response()->json([
            'data' => $reports->map(fn (InsightReport $report) => $this->summaryPayload($report))->values(),
        ]);
    }

    /**
     * Ask the analyst to write the period's summary. One paid run, so the
     * route is throttled, and the result is stored.
     */
    public function createSummary(Request $request, InsightSummaryWriter $writer): JsonResponse
    {
        $scope = StatsScope::fromRequest($request, $request->user()->tenant_id);
        $reports = new InsightReports($scope, $request->user());

        if ($reports->insights()->count() === 0) {
            throw ValidationException::withMessages([
                'from' => 'There are no analysed conversations in this period yet.',
            ]);
        }

        $report = $writer->write($request->user(), $scope, $reports, app()->getLocale());

        return response()->json(['data' => $this->summaryPayload($report->load('user:id,name'))], 201);
    }

    private function reports(Request $request): InsightReports
    {
        return new InsightReports(
            StatsScope::fromRequest($request, $request->user()->tenant_id),
            $request->user(),
        );
    }

    /** @return array<string, mixed> */
    private function summaryPayload(InsightReport $report): array
    {
        return [
            'id' => $report->id,
            'period_from' => $report->period_from?->toDateString(),
            'period_to' => $report->period_to?->toDateString(),
            'filters' => $report->filters ?? [],
            'content' => $report->content,
            'created_by' => $report->user?->name,
            'created_at' => $report->created_at?->toIso8601String(),
        ];
    }
}
