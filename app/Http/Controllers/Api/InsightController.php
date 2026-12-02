<?php

namespace App\Http\Controllers\Api;

use App\Enums\Insights\Outcome;
use App\Http\Controllers\Concerns\ChoosesWorkspaceAiKey;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\InsightReport;
use App\Models\InsightSetting;
use App\Models\Tenant;
use App\Services\Insights\InsightAnalyst;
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
                'enabled' => 'Choose which AI key the reports should use before switching them on.',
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
