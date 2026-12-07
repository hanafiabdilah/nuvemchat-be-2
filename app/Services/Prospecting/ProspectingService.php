<?php

namespace App\Services\Prospecting;

use App\Enums\Prospecting\CrawlStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Enums\Prospecting\SearchStatus;
use App\Jobs\CrawlProspectWebsite;
use App\Jobs\RunProspectSearch;
use App\Models\Prospect;
use App\Models\ProspectSearch;
use App\Models\User;
use App\Services\Prospecting\Sources\CnpjaSource;
use App\Services\Prospecting\Sources\OvertureSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A search from start to finish: two sources side by side, merged into one
 * list, each business's website read for contacts.
 *
 *   start()  → RunProspectSearch job → run()
 *              CNPJá + Overture → ProspectMerger → KnownProspects
 *              → one CrawlProspectWebsite job per prospect with a website
 *   enrich() → WebsiteCrawler → contacts merged in → KnownProspects again
 *              (a WhatsApp found on the site may be a customer's)
 *   the last crawl to finish marks the search completed.
 */
class ProspectingService
{
    public function __construct(
        private readonly CnpjaSource $cnpj,
        private readonly OvertureSource $overture,
        private readonly ProspectMerger $merger,
        private readonly KnownProspects $known,
        private readonly WebsiteCrawler $crawler,
        private readonly ProspectingBilling $billing,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated
     *
     * @throws \App\Exceptions\Billing\InsufficientCreditException the balance does not cover the cap
     */
    public function start(User $user, array $data): ProspectSearch
    {
        $tenant = $user->tenant;
        $maxResults = (int) ($data['max_results'] ?? config('prospecting.default_results', 100));

        // Before anything exists: an unaffordable search leaves no row behind.
        $this->billing->assertCanStart($tenant, $maxResults);

        $municipality = ProspectingCatalog::municipality((int) $data['municipality_id']);
        $centreLat = $data['center_lat'] ?? null;
        $centreLng = $data['center_lng'] ?? null;

        // A radius with no centre is a radius around the city: its box's middle.
        if (! empty($data['radius_km']) && ($centreLat === null || $centreLng === null)) {
            if ($box = SearchArea::municipalityBox($municipality['id'])) {
                [$centreLat, $centreLng] = SearchArea::centreOf($box);
            }
        }

        $search = ProspectSearch::create([
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'query' => $data['query'],
            'cnaes' => array_values(array_unique($data['cnaes'] ?? [])),
            'include_secondary' => (bool) ($data['include_secondary'] ?? false),
            'categories' => array_values(array_unique($data['categories'] ?? [])),
            'municipality_id' => $municipality['id'],
            'municipality_name' => $municipality['name'],
            'uf' => $municipality['uf'],
            'center_lat' => $centreLat,
            'center_lng' => $centreLng,
            'radius_km' => $data['radius_km'] ?? null,
            'filters' => [
                'exclude_mei' => (bool) ($data['exclude_mei'] ?? false),
                'head_only' => (bool) ($data['head_only'] ?? false),
                'with_phone' => (bool) ($data['with_phone'] ?? false),
            ],
            'max_results' => $maxResults,
            'status' => SearchStatus::Queued,
            'stats' => [],
        ]);

        try {
            $this->billing->charge($search, $tenant);
        } catch (\App\Exceptions\Billing\InsufficientCreditException $e) {
            // Lost the race with another purchase: nothing was charged, so the
            // search must not exist looking like it is about to run.
            $search->delete();

            throw $e;
        }

        RunProspectSearch::dispatch($search->id)->onQueue((string) config('prospecting.queue', 'default'));

        return $search;
    }

    public function run(ProspectSearch $search): void
    {
        $search->update(['status' => SearchStatus::Searching, 'started_at' => now()]);

        $cnpj = $this->cnpj->search($search);
        $overture = $this->overture->search($search);

        foreach ([...$cnpj['warnings'], ...$overture['warnings']] as $warning) {
            $search->addWarning($warning);
        }

        // Read against kept: `cnpj_records` arrived, `cnpj_queries` is what
        // CNPJá billed for them (CnpjaUsage adds these up against the monthly
        // quota), `cnpj_places` the establishments left after duplicates and
        // the cap, and — once merged — `cnpj_businesses` the ones that made it
        // into the list. Branches of one company are one business, so the
        // gap between the first and the last is what reading paid for and
        // the workspace never saw.
        $search->addStats([
            'cnpj_total' => $cnpj['total'] ?? null,
            'cnpj_records' => $cnpj['records'],
            'cnpj_queries' => $cnpj['queries'],
            'cnpj_places' => count($cnpj['places']),
            'overture_places' => count($overture['places']),
        ]);

        $bothFailed = ! $this->answered($cnpj['warnings'], 'cnpj') && ! $this->answered($overture['warnings'], 'overture');

        if ($bothFailed) {
            $search->status = SearchStatus::Failed;
            $search->finished_at = now();
            $search->save();
            $this->billing->refundAll($search);

            return;
        }

        $rows = $this->merger->merge([...$cnpj['places'], ...$overture['places']], $search->max_results);

        $prospects = DB::transaction(function () use ($search, $rows) {
            $search->prospects()->delete();

            return array_map(fn (array $row) => Prospect::create([
                ...$row,
                'tenant_id' => $search->tenant_id,
                'prospect_search_id' => $search->id,
                'status' => ProspectStatus::New,
                'crawl_status' => $this->crawlable($row) !== null ? CrawlStatus::Pending : CrawlStatus::Skipped,
            ]), $rows);
        });

        $this->known->mark($search->tenant_id, $prospects);

        $search->addStats([
            'prospects' => count($prospects),
            'cnpj_businesses' => count(array_filter($rows, fn (array $row) => ($row['cnpj_root'] ?? null) !== null)),
        ]);
        $pending = array_filter($prospects, fn (Prospect $p) => $p->crawl_status === CrawlStatus::Pending);

        if ($pending === []) {
            $this->finish($search);

            return;
        }

        $search->status = SearchStatus::Enriching;
        $search->save();

        foreach ($pending as $prospect) {
            CrawlProspectWebsite::dispatch($prospect->id)->onQueue((string) config('prospecting.crawl_queue', 'default'));
        }
    }

    public function enrich(Prospect $prospect): void
    {
        $url = $this->crawlable($prospect->only(['websites']));

        if ($url === null) {
            $prospect->update(['crawl_status' => CrawlStatus::Skipped]);

            return;
        }

        $found = $this->crawler->crawl($url);

        $phones = (array) $prospect->phones;
        $whatsapps = (array) $prospect->whatsapps;
        $emails = (array) $prospect->emails;
        $socials = (array) $prospect->socials;

        foreach ($found['whatsapps'] as $whatsapp) {
            ProspectContacts::addPhone($phones, $whatsapp['number'], 'website');
            ProspectContacts::addWhatsapp($whatsapps, $whatsapp['number'], 'website', $whatsapp['evidence']);
        }
        foreach ($found['phones'] as $number) {
            ProspectContacts::addPhone($phones, $number, 'website');
        }
        foreach ($found['emails'] as $email) {
            ProspectContacts::addEmail($emails, $email, 'website');
        }
        foreach ($found['socials'] as $social) {
            ProspectContacts::addSocial($socials, $social, 'website');
        }

        $prospect->fill([
            'phones' => $phones,
            'emails' => $emails,
            'socials' => $socials,
            'whatsapps' => $whatsapps,
            'crawl_pages' => $found['pages'],
            'crawled_at' => now(),
            'crawl_status' => $found['blocked'] ? CrawlStatus::Skipped : ($found['pages'] === [] ? CrawlStatus::Failed : CrawlStatus::Done),
            'crawl_error' => $found['blocked'] ? 'robots' : ($found['pages'] === [] ? ($found['refused'] ? 'refused' : 'unreachable') : null),
        ]);

        // The site's CNPJ, when the business came from Overture alone: it
        // proves the site is theirs and gives the person calling the register
        // number to look up.
        if ($prospect->cnpj_root === null && ($cnpj = $found['cnpjs'][0] ?? null) !== null) {
            $prospect->website_cnpj = $cnpj;
        }

        $prospect->fill(ProspectContacts::verdict($prospect->only(['phones', 'whatsapps', 'branches'])));
        $prospect->save();

        $this->known->mark($prospect->tenant_id, [$prospect]);
    }

    /** Called after every crawl: the last one closes the search. */
    public function finishIfDone(int $searchId): void
    {
        $pending = Prospect::query()
            ->where('prospect_search_id', $searchId)
            ->where('crawl_status', CrawlStatus::Pending->value)
            ->exists();

        if ($pending) {
            return;
        }

        $search = ProspectSearch::find($searchId);

        if ($search && $search->status === SearchStatus::Enriching) {
            $this->finish($search);
        }
    }

    public function finish(ProspectSearch $search): void
    {
        $counts = Prospect::query()
            ->where('prospect_search_id', $search->id)
            ->selectRaw('whatsapp_status, status, count(*) as total')
            ->groupBy('whatsapp_status', 'status')
            ->get();

        $search->addStats([
            'prospects' => (int) $counts->sum('total'),
            'known' => (int) $counts->where('status', ProspectStatus::Known)->sum('total'),
            'whatsapp_confirmed' => (int) $counts->where('whatsapp_status', 'confirmed')->sum('total'),
            'whatsapp_probable' => (int) $counts->where('whatsapp_status', 'probable')->sum('total'),
        ]);
        $search->status = SearchStatus::Completed;
        $search->finished_at = now();
        $search->save();

        $this->billing->settle($search);

        Log::info('Prospecting: search finished', ['search_id' => $search->id, 'tenant_id' => $search->tenant_id, 'stats' => $search->stats]);
    }

    /**
     * The first website worth reading: the business's own site before a
     * link-in-bio page, never a social profile.
     *
     * @param  array<string, mixed>  $row
     */
    public function crawlable(array $row): ?string
    {
        $websites = (array) ($row['websites'] ?? []);
        usort($websites, fn ($a, $b) => (WebLinks::classify($a['url']) === WebLinks::SITE ? 0 : 1) <=> (WebLinks::classify($b['url']) === WebLinks::SITE ? 0 : 1));

        foreach ($websites as $website) {
            if (in_array(WebLinks::classify($website['url']), [WebLinks::SITE, WebLinks::BIO], true)) {
                return $website['url'];
            }
        }

        return null;
    }

    /** @param  list<string>  $warnings */
    private function answered(array $warnings, string $source): bool
    {
        foreach ($warnings as $warning) {
            // A partial answer is still an answer: it delivered what it read.
            if (str_starts_with($warning, $source.'_') && $warning !== 'cnpj_partial') {
                return false;
            }
        }

        return true;
    }
}
