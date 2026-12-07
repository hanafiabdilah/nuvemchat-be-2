<?php

namespace App\Http\Controllers\Api\Crm;

use App\Enums\Crm\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Crm\CrmPresenter;
use App\Models\Lead;
use App\Models\LeadGroup;
use App\Models\User;
use App\Services\Crm\LeadGroups;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * CRM › Leads › Groups. A group belongs to the workspace; its counts and
 * value only count the leads the viewer may see.
 */
class LeadGroupController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'owner' => ['nullable', 'string', 'max:20'],
            // Every group at once, for the pickers.
            'all' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();

        $query = LeadGroup::query()
            ->where('tenant_id', $user->tenant_id)
            ->when($data['search'] ?? null, fn (Builder $q, string $search) => $q->where('name', 'like', '%'.$search.'%'))
            ->when($data['owner'] ?? null, function (Builder $q, string $owner) use ($user) {
                match ($owner) {
                    'none' => $q->whereNull('owner_user_id'),
                    'me' => $q->where('owner_user_id', $user->id),
                    default => $q->where('owner_user_id', (int) $owner),
                };
            })
            ->orderBy('name');

        if ($request->boolean('all')) {
            return response()->json([
                'data' => $query->limit(2000)->get(['id', 'name'])->map(fn (LeadGroup $g) => ['id' => $g->id, 'name' => $g->name])->values(),
            ]);
        }

        $page = $this->withTotals($query, $user)->with('owner:id,name,avatar_path')->paginate($data['per_page'] ?? 50);

        return response()->json([
            'data' => collect($page->items())->map(fn (LeadGroup $group) => CrmPresenter::leadGroup($group))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $id)
    {
        $user = $request->user();
        $group = $this->withTotals(LeadGroup::query()->whereKey($this->group($request, $id)->id), $user)
            ->with('owner:id,name,avatar_path')
            ->firstOrFail();

        $leads = Lead::query()
            ->visibleTo($user)
            ->where('group_id', $group->id)
            ->with(['customer:id,name,status', 'owner:id,name,avatar_path', 'group:id,name'])
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        return response()->json([
            'data' => CrmPresenter::leadGroup($group),
            'leads' => $leads->map(fn (Lead $lead) => CrmPresenter::lead($lead))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $this->validated($request, $user->tenant_id, creating: true);

        $group = LeadGroup::create(['tenant_id' => $user->tenant_id, 'owner_user_id' => $user->id, ...$data]);

        return response()->json(['data' => CrmPresenter::leadGroup($group->load('owner'))], 201);
    }

    public function update(Request $request, string $id)
    {
        $group = $this->group($request, $id);
        $group->fill($this->validated($request, $group->tenant_id, creating: false))->save();

        return response()->json(['data' => CrmPresenter::leadGroup(
            $this->withTotals(LeadGroup::query()->whereKey($group->id), $request->user())->with('owner:id,name,avatar_path')->firstOrFail()
        )]);
    }

    /** Its leads stay, without a group. */
    public function destroy(Request $request, string $id)
    {
        LeadGroups::delete($this->group($request, $id));

        return response()->json(['message' => __('crm.lead_groups.deleted')]);
    }

    /** Lead counts and the open value, over the leads the viewer may see. */
    private function withTotals(Builder $query, User $user): Builder
    {
        $open = array_map(fn (LeadStatus $status) => $status->value, array_filter(LeadStatus::cases(), fn (LeadStatus $status) => $status->isOpen()));

        return $query
            ->withCount(['leads' => fn (Builder $q) => $q->visibleTo($user)])
            ->withCount(['leads as open_leads_count' => fn (Builder $q) => $q->visibleTo($user)->whereIn('status', $open)])
            ->withSum(['leads as open_value_cents' => fn (Builder $q) => $q->visibleTo($user)->whereIn('status', $open)], 'value_cents');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, int $tenantId, bool $creating): array
    {
        $sometimes = $creating ? [] : ['sometimes'];

        return $request->validate([
            'name' => [...$sometimes, 'required', 'string', 'max:255'],
            'description' => [...$sometimes, 'nullable', 'string', 'max:2000'],
            'owner_user_id' => [...$sometimes, 'nullable', 'integer', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
        ]);
    }

    private function group(Request $request, string $id): LeadGroup
    {
        $group = LeadGroup::query()->where('tenant_id', $request->user()->tenant_id)->find($id);

        if (! $group) {
            throw new HttpException(404, __('crm.lead_groups.not_found'));
        }

        return $group;
    }
}
