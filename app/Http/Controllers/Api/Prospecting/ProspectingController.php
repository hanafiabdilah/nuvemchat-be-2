<?php

namespace App\Http\Controllers\Api\Prospecting;

use App\Enums\Prospecting\CrawlStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Enums\Prospecting\SearchStatus;
use App\Exceptions\Billing\InsufficientCreditException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Prospecting\ProspectResource;
use App\Http\Resources\Prospecting\ProspectSearchResource;
use App\Models\Prospect;
use App\Models\ProspectSearch;
use App\Services\Prospecting\ProspectImporter;
use App\Services\Prospecting\ProspectingBilling;
use App\Services\Prospecting\ProspectingCatalog;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\Prospecting\ProspectingService;
use App\Services\Prospecting\ProspectOwners;
use App\Services\Prospecting\SearchArea;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * CRM › Prospecting: searches by segment and city, the businesses they found,
 * and importing the chosen ones into the CRM.
 */
class ProspectingController extends Controller
{
    /** What the search form needs: whether it can run, and what it costs. */
    public function meta(Request $request, ProspectingBilling $billing)
    {
        return response()->json([
            'data' => [
                'enabled' => ProspectingConfig::enabled(),
                'cnpj_available' => ProspectingConfig::cnpjAvailable(),
                'max_results' => (int) config('prospecting.max_results'),
                'default_results' => (int) config('prospecting.default_results'),
                ...$billing->quote($request->user()->tenant),
            ],
        ]);
    }

    public function cnaes(Request $request)
    {
        $q = (string) $request->query('q', '');

        return response()->json(['data' => ProspectingCatalog::search(ProspectingCatalog::cnaes(), $q, ['id', 'name'])]);
    }

    public function categories(Request $request)
    {
        $q = (string) $request->query('q', '');

        return response()->json(['data' => ProspectingCatalog::search(ProspectingCatalog::categories(), $q, ['name_pt', 'name', 'id'])]);
    }

    public function municipalities(Request $request)
    {
        $q = (string) $request->query('q', '');

        return response()->json(['data' => ProspectingCatalog::search(ProspectingCatalog::municipalities(), $q, ['name', 'uf'], 20)]);
    }

    public function index(Request $request)
    {
        $searches = ProspectSearch::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('user:id,name')
            ->latest('id')
            ->paginate(30);

        return ProspectSearchResource::collection($searches);
    }

    public function store(Request $request, ProspectingService $service)
    {
        if (! ProspectingConfig::enabled()) {
            throw new HttpException(503, __('prospecting.unavailable'));
        }

        $data = $request->validate([
            'query' => ['required', 'string', 'max:120'],
            'municipality_id' => ['required', 'integer', function ($attribute, $value, $fail) {
                if (ProspectingCatalog::municipality((int) $value) === null) {
                    $fail(__('prospecting.unknown_municipality'));
                }
            }],
            'cnaes' => ['nullable', 'array', 'max:20'],
            'cnaes.*' => ['string', function ($attribute, $value, $fail) {
                if (! ProspectingCatalog::isCnae((string) $value)) {
                    $fail(__('prospecting.unknown_cnae'));
                }
            }],
            'include_secondary' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', function ($attribute, $value, $fail) {
                if (! ProspectingCatalog::isCategory((string) $value)) {
                    $fail(__('prospecting.unknown_category'));
                }
            }],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
            'center_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:center_lng'],
            'center_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:center_lat'],
            'exclude_mei' => ['nullable', 'boolean'],
            'head_only' => ['nullable', 'boolean'],
            'with_phone' => ['nullable', 'boolean'],
            'max_results' => ['nullable', 'integer', 'min:10', 'max:'.(int) config('prospecting.max_results')],
        ]);

        if (empty($data['cnaes']) && empty($data['categories'])) {
            throw ValidationException::withMessages(['cnaes' => __('prospecting.nothing_to_search')]);
        }

        // One search at a time per workspace: each holds a DuckDB read and a
        // burst of website crawls, and a second one started while the first
        // runs only queues behind it. Not a limit on how many — start the
        // next one as soon as this one has its list.
        $running = ProspectSearch::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereIn('status', [SearchStatus::Queued->value, SearchStatus::Searching->value])
            ->exists();

        if ($running) {
            return response()->json(['message' => __('prospecting.search_running'), 'code' => 'search_running'], 409);
        }

        try {
            $search = $service->start($request->user(), $data);
        } catch (InsufficientCreditException $e) {
            // The amounts, not a bare refusal: the form shows how much to add.
            return response()->json([
                'message' => __('prospecting.insufficient_credit'),
                'code' => 'insufficient_credit',
                'balance_cents' => $e->balanceCents,
                'required_cents' => $e->requiredCents,
                'shortfall_cents' => $e->shortfallCents(),
                'currency' => $e->currency,
            ], 422);
        }

        return (new ProspectSearchResource($search->load('user:id,name')))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id)
    {
        $search = $this->search($request, $id)->load('user:id,name');

        return (new ProspectSearchResource($search))->additional([
            'progress' => $this->progress($search),
            // [minLng, minLat, maxLng, maxLat], so the map frames the city before any business lands.
            'area' => SearchArea::knownBoxFor($search),
        ]);
    }

    /**
     * Where a search stands right now, counted from its rows rather than its
     * stats: stats are written when a step ends, and the page that watches a
     * search run wants the websites read so far and the WhatsApp found so far.
     */
    private function progress(ProspectSearch $search): array
    {
        $rows = Prospect::query()
            ->where('prospect_search_id', $search->id)
            ->selectRaw('crawl_status, whatsapp_status, status, count(*) as total')
            ->groupBy('crawl_status', 'whatsapp_status', 'status')
            ->get();

        $count = fn (string $column, string $value) => (int) $rows->filter(fn ($row) => $this->value($row->{$column}) === $value)->sum('total');
        $crawled = $count('crawl_status', CrawlStatus::Done->value) + $count('crawl_status', CrawlStatus::Failed->value);
        $pending = $count('crawl_status', CrawlStatus::Pending->value);
        // A site blocked by robots.txt was still looked at; only one that was
        // never queued (no website) stays out of "websites".
        $blocked = Prospect::query()
            ->where('prospect_search_id', $search->id)
            ->where('crawl_status', CrawlStatus::Skipped->value)
            ->where('crawl_error', 'robots')
            ->count();

        return [
            'prospects' => (int) $rows->sum('total'),
            'websites' => $crawled + $pending + $blocked,
            'websites_read' => $crawled + $blocked,
            'whatsapp_confirmed' => $count('whatsapp_status', 'confirmed'),
            'whatsapp_probable' => $count('whatsapp_status', 'probable'),
            'whatsapp_none' => $count('whatsapp_status', 'none'),
            'known' => $count('status', ProspectStatus::Known->value),
            'imported' => $count('status', ProspectStatus::Imported->value),
            'discarded' => $count('status', ProspectStatus::Discarded->value),
        ];
    }

    private function value(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    }

    public function destroy(Request $request, string $id)
    {
        $search = $this->search($request, $id);

        // Not while it runs: the unused part of its charge is given back when
        // it finishes, and a deleted search never finishes.
        if ($search->status->isRunning()) {
            return response()->json(['message' => __('prospecting.search_running'), 'code' => 'search_running'], 409);
        }

        $search->delete();

        return response()->json(['message' => __('prospecting.search_deleted')]);
    }

    public function prospects(Request $request, string $id, ProspectOwners $owners)
    {
        $search = $this->search($request, $id);
        $data = $request->validate([
            ...$this->filterRules(),
            'sort' => ['nullable', Rule::in(['reach', 'name'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = $this->filtered($search, $data);

        if (($data['sort'] ?? 'reach') === 'name') {
            $query->orderBy('name');
        } else {
            $query->orderByRaw("case whatsapp_status when 'confirmed' then 0 when 'probable' then 1 else 2 end");
        }

        $page = $query->orderBy('id')->paginate($data['per_page'] ?? 50);
        $owners->attach($search->tenant_id, $page->getCollection());

        return ProspectResource::collection($page);
    }

    /**
     * Every business of a search that the list's filters keep, as a point on
     * the map — the list is paged, the map is not. Only what a marker needs.
     */
    public function points(Request $request, string $id)
    {
        $search = $this->search($request, $id);
        $data = $request->validate($this->filterRules());

        $points = $this->filtered($search, $data)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->orderBy('id')
            ->limit((int) config('prospecting.max_results', 5000))
            ->get(['id', 'name', 'lat', 'lng', 'whatsapp_status', 'status', 'crawl_status'])
            ->map(fn (Prospect $prospect) => [
                'id' => $prospect->id,
                'name' => $prospect->name,
                'lat' => (float) $prospect->lat,
                'lng' => (float) $prospect->lng,
                'whatsapp_status' => $prospect->whatsapp_status->value,
                'status' => $prospect->status->value,
                'crawl_status' => $prospect->crawl_status->value,
            ]);

        return response()->json(['data' => $points]);
    }

    private function filterRules(): array
    {
        return [
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::enum(ProspectStatus::class)],
            'whatsapp' => ['nullable', 'array'],
            'whatsapp.*' => [Rule::in(['confirmed', 'probable', 'none'])],
            'source' => ['nullable', Rule::in(['cnpj', 'both', 'no_cnpj'])],
            'search' => ['nullable', 'string', 'max:120'],
        ];
    }

    /** The list's filters, shared by the list and the map so both show the same businesses. */
    private function filtered(ProspectSearch $search, array $data)
    {
        return Prospect::query()
            ->where('prospect_search_id', $search->id)
            ->when($data['status'] ?? null, fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->when($data['whatsapp'] ?? null, fn ($q, $values) => $q->whereIn('whatsapp_status', $values))
            ->when($data['source'] ?? null, function ($q, $source) {
                match ($source) {
                    'cnpj' => $q->whereNotNull('cnpj_root'),
                    'no_cnpj' => $q->whereNull('cnpj_root'),
                    'both' => $q->whereNotNull('cnpj_root')->where('sources', 'like', '%overture%'),
                };
            })
            ->when($data['search'] ?? null, function ($q, $text) {
                $like = '%'.$text.'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('legal_name', 'like', $like)->orWhere('cnpj', 'like', $like));
            });
    }

    public function prospect(Request $request, string $id, ProspectOwners $owners)
    {
        $prospect = $this->prospectFor($request, $id);
        $owners->attach($prospect->tenant_id, [$prospect]);

        return new ProspectResource($prospect);
    }

    public function import(Request $request, ProspectImporter $importer)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $prospects = Prospect::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereIn('id', $data['ids'])
            ->get();

        $result = $importer->import($request->user(), $prospects);

        return response()->json([
            'data' => $result,
            'message' => trans_choice('prospecting.imported', $result['imported'], ['count' => $result['imported']]),
        ]);
    }

    public function discard(Request $request, string $id)
    {
        $prospect = $this->prospectFor($request, $id);

        if ($prospect->status === ProspectStatus::Imported) {
            return response()->json(['message' => __('prospecting.already_imported'), 'code' => 'already_imported'], 409);
        }

        $prospect->update(['status' => $prospect->status === ProspectStatus::Discarded ? ProspectStatus::New : ProspectStatus::Discarded]);

        return new ProspectResource($prospect);
    }

    private function search(Request $request, string $id): ProspectSearch
    {
        $search = ProspectSearch::query()->where('tenant_id', $request->user()->tenant_id)->find($id);

        if (! $search) {
            throw new HttpException(404, __('prospecting.search_not_found'));
        }

        return $search;
    }

    private function prospectFor(Request $request, string $id): Prospect
    {
        $prospect = Prospect::query()->where('tenant_id', $request->user()->tenant_id)->find($id);

        if (! $prospect) {
            throw new HttpException(404, __('prospecting.prospect_not_found'));
        }

        return $prospect;
    }
}
