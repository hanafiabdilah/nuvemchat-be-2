<?php

namespace App\Http\Controllers\Api\Crm;

use App\Enums\Crm\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Crm\CrmPresenter;
use App\Models\CrmActivity;
use App\Models\CrmTask;
use App\Models\Lead;
use App\Models\User;
use App\Services\Crm\CustomFieldFilter;
use App\Services\Crm\CustomFields;
use App\Services\Crm\NextTasks;
use App\Services\Crm\LeadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** CRM › Leads. */
class LeadController extends Controller
{
    /** The columns the list can be ordered by: the lead's own, not fields read from elsewhere. */
    public const SORTS = ['title', 'value', 'score', 'created', 'owner', 'contacted'];

    public function __construct(
        private readonly LeadService $leads,
    ) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::in(LeadStatus::values())],
            'owner' => ['nullable', 'string', 'max:20'],
            'customer_id' => ['nullable', 'integer'],
            // A group id, or `none` for leads outside every group.
            'group' => ['nullable', 'string', 'max:20'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // A column header clicked; absent = newest first.
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            // The workspace's own fields: the lead's, and the person's it is
            // linked to (both are columns of this list). See CustomFieldFilter.
            ...CustomFieldFilter::rules('custom'),
            ...CustomFieldFilter::rules('customer_custom'),
        ]);

        $user = $request->user();

        $page = CustomFieldFilter::applyToLeads(Lead::query(), $user->tenant_id, $data['custom'] ?? [], $data['customer_custom'] ?? [])
            ->visibleTo($user)
            // The customer's own e-mail, phone and fields come too: the list can
            // show them as columns next to the lead's.
            ->with(['customer:id,name,status,email,phone,custom_fields', 'owner:id,name,avatar_path', 'group:id,name'])
            ->when($data['search'] ?? null, function (Builder $q, string $search) {
                $like = '%'.$search.'%';
                $q->where(fn (Builder $w) => $w
                    ->where('title', 'like', $like)
                    ->orWhere('tax_id', 'like', $like)
                    ->orWhere('website', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', $like)));
            })
            ->when($data['group'] ?? null, fn (Builder $q, string $group) => $group === 'none'
                ? $q->whereNull('group_id')
                : $q->where('group_id', (int) $group))
            ->when($data['status'] ?? null, fn (Builder $q, array $status) => $q->whereIn('status', $status))
            ->when($data['customer_id'] ?? null, fn (Builder $q, int $customer) => $q->where('customer_id', $customer))
            ->when($data['owner'] ?? null, function (Builder $q, string $owner) use ($user) {
                match ($owner) {
                    'none' => $q->whereNull('owner_user_id'),
                    'me' => $q->where('owner_user_id', $user->id),
                    default => $q->where('owner_user_id', (int) $owner),
                };
            })
            ->tap(fn (Builder $q) => self::sort($q, $data['sort'] ?? null, $data['direction'] ?? 'desc'))
            ->paginate($data['per_page'] ?? 50);

        $nextTasks = NextTasks::forLeads(collect($page->items())->pluck('id'));

        return response()->json([
            'data' => collect($page->items())
                ->map(fn (Lead $lead) => CrmPresenter::lead($lead) + ['next_task' => $nextTasks[$lead->id] ?? null])
                ->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $id)
    {
        $lead = $this->visible($request, $id);
        $lead->load(['customer', 'owner', 'group']);

        return response()->json([
            'data' => CrmPresenter::lead($lead),
            'custom_field_definitions' => CustomFields::definitions($lead->tenant_id, 'lead')->map->only(['key', 'label', 'type', 'options'])->values(),
            'activities' => CrmActivity::query()->where('subject_type', 'lead')->where('subject_id', $lead->id)
                ->with('user:id,name')->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get()
                ->map(fn ($activity) => CrmPresenter::activity($activity))->values(),
            'tasks' => CrmTask::query()->where('subject_type', 'lead')->where('subject_id', $lead->id)
                ->with(['assignee:id,name,avatar_path', 'creator:id,name'])->orderByRaw('completed_at IS NOT NULL')->orderBy('due_at')->get()
                ->map(fn ($task) => CrmPresenter::task($task))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $lead = $this->leads->create($user, $this->leads->validate($user->tenant_id, $request->all(), creating: true));

        return response()->json(['data' => CrmPresenter::lead($lead)], 201);
    }

    public function update(Request $request, string $id)
    {
        $lead = $this->visible($request, $id);
        $lead = $this->leads->update($lead, $request->user(), $this->leads->validate($lead->tenant_id, $request->all(), creating: false));

        return response()->json(['data' => CrmPresenter::lead($lead)]);
    }

    public function convert(Request $request, string $id)
    {
        $lead = $this->visible($request, $id);

        $deal = $this->leads->convert($lead, $request->user(), $request->only(['pipeline_id', 'stage_id', 'title', 'value_cents', 'expected_close_date']));

        return response()->json(['data' => CrmPresenter::deal($deal)], 201);
    }

    public function destroy(Request $request, string $id)
    {
        $this->leads->delete($this->visible($request, $id), $request->user());

        return response()->json(['message' => __('crm.leads.deleted')]);
    }

    private function visible(Request $request, string $id): Lead
    {
        $lead = Lead::query()->visibleTo($request->user())->find($id);

        if (! $lead) {
            throw new HttpException(404, __('crm.leads.not_found'));
        }

        return $lead;
    }

    /**
     * Order the page by one column. Leads with nothing in it (never contacted,
     * no value, nobody in charge) go last whichever way it is read, and the id
     * keeps pages from overlapping when values tie.
     */
    private static function sort(Builder $query, ?string $sort, string $direction): void
    {
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        match ($sort) {
            'title' => $query->orderBy('crm_leads.title', $direction),
            'score' => $query->orderBy('crm_leads.score', $direction),
            'created' => $query->orderBy('crm_leads.id', $direction),
            'value' => $query->orderByRaw('crm_leads.value_cents IS NULL')->orderBy('crm_leads.value_cents', $direction),
            'contacted' => $query->orderByRaw('crm_leads.contacted_at IS NULL')->orderBy('crm_leads.contacted_at', $direction),
            'owner' => $query->orderByRaw('crm_leads.owner_user_id IS NULL')
                ->orderBy(User::query()->select('name')->whereColumn('users.id', 'crm_leads.owner_user_id'), $direction),
            default => null,
        };

        $query->orderBy('crm_leads.id', $sort === 'created' ? $direction : 'desc');
    }
}
