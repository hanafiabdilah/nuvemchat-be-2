<?php

use App\Enums\Prospecting\CrawlStatus;
use App\Enums\Prospecting\ProspectStatus;
use App\Enums\Prospecting\SearchStatus;
use App\Models\Company;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Prospect;
use App\Models\ProspectSearch;
use App\Models\Setting;
use App\Services\Prospecting\ContactExtractor;
use App\Services\Prospecting\FoundPlace;
use App\Services\Prospecting\ProspectingConfig;
use App\Services\Prospecting\ProspectMerger;
use App\Services\Prospecting\ProspectPhone;
use App\Services\Prospecting\Sources\OvertureSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\CrmFixtures;

/*
 * Prospecting: two sources searched side by side (the CNPJ register through
 * CNPJá, Overture Maps through DuckDB), merged into one row per business, each
 * website read for its WhatsApp, and the chosen ones imported into the CRM.
 */

uses(RefreshDatabase::class);

const PASSO_FUNDO = 4314100;

/**
 * A workspace member who may search. Searches are free unless a test sets a
 * price, so the suites about finding businesses are not about money.
 */
function prospectingUser(array $extra = []): App\Models\User
{
    Setting::set(ProspectingConfig::KEY_PRICE_CENTS, '0');

    return CrmFixtures::user([...CrmFixtures::EDITOR, 'prospecting.use', ...$extra]);
}

function fundWallet(App\Models\User $user, int $cents): void
{
    CreditWallet::create(['tenant_id' => $user->tenant_id, 'balance_cents' => $cents, 'currency' => 'BRL']);
}

/** CNPJá answering with these offices, IBGE with Passo Fundo's square, and nothing else. */
function fakeRegister(array $offices): void
{
    Http::fake([
        'servicodados.ibge.gov.br/*' => Http::response(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-52.5, -28.35], [-52.2, -28.35], [-52.2, -28.12], [-52.5, -28.12]]]],
        ]]]),
        'api.cnpja.com/v2/establishments*' => Http::response(cnpjPage($offices)),
    ]);
}

/** IBGE's mesh for a square around Passo Fundo. */
function fakeIbgeMesh(): void
{
    Http::fake([
        'servicodados.ibge.gov.br/*' => Http::response(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-52.5, -28.35], [-52.2, -28.35], [-52.2, -28.12], [-52.5, -28.12], [-52.5, -28.35]]]],
        ]]]),
    ]);
}

/** DuckDB answering with these rows, written where the SQL asked. */
function fakeDuckdb(array $rows): void
{
    Process::fake(function (PendingProcess $process) use ($rows) {
        preg_match("/\) TO '([^']+)'/", (string) $process->input, $m);
        file_put_contents(str_replace("''", "'", $m[1]), json_encode($rows));

        return Process::result('');
    });
}

/** One establishment as CNPJá v2 returns it (GET /v2/establishments). */
function cnpjOffice(string $cnpj, array $overrides = []): array
{
    $record = array_replace_recursive([
        'taxId' => $cnpj,
        'tradeName' => 'Byte Informática',
        'type' => ['code' => substr($cnpj, 8, 4) === '0001' ? 'HEAD' : 'BRANCH', 'label' => 'Matriz'],
        'status' => ['code' => 'ACTIVE', 'label' => 'Ativa'],
        'company' => [
            'id' => substr($cnpj, 0, 8),
            'legalName' => 'XYZ COMERCIO DE INFORMATICA LTDA',
            'size' => ['code' => 'MICRO', 'label' => 'Microempresa'],
            'taxRegime' => ['type' => ['code' => 'SIMPLES_NACIONAL', 'label' => 'Simples Nacional']],
        ],
        'address' => ['municipality' => (string) PASSO_FUNDO, 'city' => 'Passo Fundo', 'state' => 'RS', 'postalCode' => '99010000', 'street' => 'Rua Morom', 'number' => '1500', 'district' => 'Centro'],
        'primaryActivity' => ['code' => '4751201', 'label' => 'Comércio varejista especializado de equipamentos e suprimentos de informática'],
    ], array_diff_key($overrides, ['phones' => 1, 'emails' => 1]));

    // Lists are replaced whole: a recursive merge would keep the defaults' tail.
    $record['phones'] = $overrides['phones'] ?? [
        ['number' => '+555433112233', 'type' => ['code' => 'LANDLINE']],
        ['number' => '+5554999887766', 'type' => ['code' => 'MOBILE']],
    ];
    $record['emails'] = $overrides['emails'] ?? [['address' => 'contato@byteinfo.com.br', 'type' => ['code' => 'CORPORATE']]];

    return $record;
}

/** A v2 search page. */
function cnpjPage(array $records, ?string $next = null, ?int $total = null): array
{
    return ['total' => $total ?? count($records), 'limit' => 100, 'nextCursor' => $next, 'records' => $records];
}

test('phones from every source end up in one spelling', function () {
    expect(ProspectPhone::fromParts('54', '999887766'))->toBe('5554999887766')
        ->and(ProspectPhone::normalize('+55 54 9988-7766'))->toBe('5554999887766')
        ->and(ProspectPhone::normalize('+555499993381'))->toBe('5554999993381')
        ->and(ProspectPhone::normalize('(54) 3311-2233'))->toBe('555433112233')
        ->and(ProspectPhone::normalize('99010-000'))->toBeNull()
        ->and(ProspectPhone::kind('5554999887766'))->toBe(ProspectPhone::MOBILE)
        ->and(ProspectPhone::kind('555433112233'))->toBe(ProspectPhone::LANDLINE)
        ->and(ProspectPhone::fromWhatsappLink('https://wa.me/5554999498852?text=oi'))->toBe('5554999498852')
        ->and(ProspectPhone::fromWhatsappLink('https://api.whatsapp.com/send?phone=5554991466506&text=x'))->toBe('5554991466506');
});

test('a page gives its WhatsApp links, labelled numbers, profiles and CNPJ — not every digit run', function () {
    $html = <<<'HTML'
    <html><body>
      <a href="https://wa.me/5554999498852">Fale no WhatsApp</a>
      <a href="/contato">Contato</a>
      <a href="/produtos">Produtos</a>
      <a href="https://www.instagram.com/byteinfo/?hl=pt">Insta</a>
      <a href="https://www.instagram.com/p/ABC123/">a post</a>
      <a href="https://www.facebook.com/sharer.php?u=x">share</a>
      <a href="tel:+555433112233">Ligue</a>
      <a href="https://linktr.ee/byteinfo">links</a>
      <p>WhatsApp: (54) 99123-4567 · CEP 99010-000 · Pedido 5554123456789</p>
      <footer>CNPJ 11.222.333/0001-81 — contato@byteinfo.com.br</footer>
      <script>var x = "whatsapp 54 99999 0000";</script>
    </body></html>
    HTML;

    $found = ContactExtractor::extract($html, 'https://byteinfo.com.br/');

    expect(array_column($found['whatsapps'], 'number'))->toEqualCanonicalizing(['5554999498852', '5554991234567'])
        ->and($found['phones'])->toBe(['555433112233'])
        ->and($found['socials'])->toBe(['https://instagram.com/byteinfo'])
        ->and($found['cnpjs'])->toBe(['11222333000181'])
        ->and($found['emails'])->toBe(['contato@byteinfo.com.br'])
        ->and($found['next'])->toBe(['https://byteinfo.com.br/contato'])
        ->and($found['bio'])->toBe(['https://linktr.ee/byteinfo']);

    expect(ContactExtractor::validCnpj('11222333000182'))->toBeFalse();
});

test('branches of one CNPJ and the listings of the same shop become one business', function () {
    $head = new FoundPlace('cnpj', '11222333000181', 'Byte Informática', 'XYZ COMERCIO LTDA', '11222333000181', true, postcode: '99010-000', phones: ['555433112233']);
    $branch = new FoundPlace('cnpj', '11222333000262', 'Byte Informática', 'XYZ COMERCIO LTDA', '11222333000262', false, postcode: '99020-000', phones: ['5554999887766']);
    $listing = new FoundPlace('overture', 'ov-1', 'Byte Informática', postcode: '99020000', phones: ['5554999887766'], websites: ['https://byteinfo.com.br'], socials: ['https://instagram.com/byteinfo']);
    $chainA = new FoundPlace('overture', 'ov-2', 'Brunline Informática', phones: ['5554991155970']);
    $chainB = new FoundPlace('overture', 'ov-3', 'Brunline Informática Ltda', phones: ['555430456033']);
    $loner = new FoundPlace('overture', 'ov-4', 'Info Center', phones: ['5554988880000'], whatsapps: ['5554988880000']);

    $prospects = (new ProspectMerger)->merge([$head, $branch, $listing, $chainA, $chainB, $loner], 10);
    $byName = collect($prospects)->keyBy('name');

    expect($prospects)->toHaveCount(3);

    $byte = $byName['Byte Informática'];
    expect($byte['cnpj_root'])->toBe('11222333')
        ->and($byte['branches'])->toHaveCount(2)
        ->and($byte['sources'])->toEqualCanonicalizing(['cnpj', 'overture'])
        ->and($byte['branches'][1]['overture_id'])->toBe('ov-1')
        ->and($byte['whatsapp_status'])->toBe('probable')
        ->and(array_column($byte['socials'], 'url'))->toBe(['https://instagram.com/byteinfo']);

    expect($byName['Brunline Informática']['branches'])->toHaveCount(2)
        ->and($byName['Brunline Informática']['cnpj_root'])->toBeNull();

    expect($byName['Info Center']['whatsapp_status'])->toBe('confirmed');
});

test('a phone shared by two companies never joins them', function () {
    $a = new FoundPlace('cnpj', '11111111000191', 'Loja A', 'A LTDA', '11111111000191', true, phones: ['555433330000']);
    $b = new FoundPlace('cnpj', '22222222000191', 'Loja B', 'B LTDA', '22222222000191', true, phones: ['555433330000']);
    $listing = new FoundPlace('overture', 'ov-9', 'Loja A', phones: ['555433330000']);

    $prospects = (new ProspectMerger)->merge([$a, $b, $listing], 10);

    expect(collect($prospects)->pluck('cnpj_root')->filter()->sort()->values()->all())->toBe(['11111111', '22222222']);
});

test('one WhatsApp for every unit, or one per unit', function () {
    $a = new FoundPlace('cnpj', '33333333000191', 'Rede X', 'X LTDA', '33333333000191', true, phones: ['5554911110000']);
    $b = new FoundPlace('cnpj', '33333333000272', 'Rede X', 'X LTDA', '33333333000272', false, phones: ['5554922220000']);
    $c = new FoundPlace('cnpj', '44444444000191', 'Rede Y', 'Y LTDA', '44444444000191', true, phones: ['5554933330000']);
    $d = new FoundPlace('cnpj', '44444444000272', 'Rede Y', 'Y LTDA', '44444444000272', false, phones: ['5554933330000']);

    $prospects = collect((new ProspectMerger)->merge([$a, $b, $c, $d], 10))->keyBy('name');

    expect($prospects['Rede X']['whatsapp_scope'])->toBe('per_branch')
        ->and($prospects['Rede Y']['whatsapp_scope'])->toBe('single');
});

test('the Overture SQL only ever carries checked values', function () {
    $sql = (new OvertureSource)->sql(['computer_store', "x'; DROP"], [-52.5, -28.35, -52.2, -28.12], 300, "/tmp/it's.json");

    expect($sql)->toContain("list_has_any(taxonomy.hierarchy, ['computer_store','x'])")
        ->and($sql)->toContain('bbox.xmin BETWEEN -52.500000 AND -52.200000')
        ->and($sql)->toContain("TO '/tmp/it''s.json'")
        ->and($sql)->toContain('release/2026-11-18.0/theme=places/type=place/*');
});

test('a search runs both sources, merges, reads websites and finishes', function () {
    config(['prospecting.enabled' => true]);
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'cnpja-key');
    $user = prospectingUser();

    Http::fake([
        'servicodados.ibge.gov.br/*' => Http::response(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature',
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-52.5, -28.35], [-52.2, -28.35], [-52.2, -28.12], [-52.5, -28.12]]]],
        ]]]),
        'api.cnpja.com/v2/establishments*' => Http::response(cnpjPage([
            cnpjOffice('11222333000181'),
            cnpjOffice('55666777000108', [
                'tradeName' => null,
                'company' => ['id' => '55666777', 'legalName' => 'ANTONIO SILVA 12345678900', 'taxRegime' => ['type' => ['code' => 'SIMPLES_NACIONAL_SIMEI']]],
                'phones' => [['number' => '+5554991000000', 'type' => ['code' => 'MOBILE']]],
                'emails' => [
                    ['address' => 'antonio@gmail.com', 'type' => ['code' => 'CONSUMER']],
                    ['address' => 'fiscal@contabilidadexyz.com.br', 'type' => ['code' => 'ACCOUNTING']],
                ],
            ]),
        ])),
        'byteinfo.com.br/robots.txt' => Http::response("User-agent: *\nDisallow: /admin"),
        'byteinfo.com.br/contato' => Http::response('<html><body><a href="https://wa.me/5554999000111">Zap</a></body></html>', 200, ['Content-Type' => 'text/html']),
        'byteinfo.com.br*' => Http::response('<html><body><a href="/contato">Fale conosco</a><a href="https://instagram.com/byteinfo">ig</a></body></html>', 200, ['Content-Type' => 'text/html']),
    ]);

    fakeDuckdb([
        ['id' => 'ov-1', 'name' => 'Byte Informática', 'category' => 'computer_store', 'confidence' => 0.9, 'websites' => ['https://byteinfo.com.br'], 'socials' => [], 'emails' => null, 'phones' => ['+5554999887766'], 'brand' => null, 'addresses' => [['freeform' => 'Rua Morom, 1500', 'locality' => 'Passo Fundo', 'postcode' => '99010-000', 'region' => 'BR-RS', 'country' => 'BR']], 'lng' => -52.4, 'lat' => -28.26],
        ['id' => 'ov-2', 'name' => 'Vtek Soluções em TI', 'category' => 'it_service_and_computer_repair', 'confidence' => 0.1, 'websites' => ['https://wa.me/5554999498852'], 'socials' => ['https://www.facebook.com/434089000007410'], 'emails' => null, 'phones' => ['+5554999498852'], 'brand' => null, 'addresses' => [['locality' => 'Passo Fundo', 'region' => 'RS', 'country' => 'BR']], 'lng' => -52.41, 'lat' => -28.25],
    ]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'Loja de informática',
        'municipality_id' => PASSO_FUNDO,
        'cnaes' => ['4751201'],
        'categories' => ['computer_store', 'it_service_and_computer_repair'],
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));

    expect($search->status)->toBe(SearchStatus::Completed)
        ->and($search->stats['prospects'])->toBe(3)
        ->and($search->stats['whatsapp_confirmed'])->toBe(2);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'api.cnpja.com/v2/establishments')
        && $request->header('Authorization')[0] === 'cnpja-key'
        && $request['primaryActivity.code.in'] === '4751201'
        && $request['address.municipality.in'] === (string) PASSO_FUNDO
        && $request['status.code.in'] === 'ACTIVE');

    $byte = Prospect::where('cnpj_root', '11222333')->first();
    expect($byte->sources)->toEqualCanonicalizing(['cnpj', 'overture'])
        ->and($byte->crawl_status)->toBe(CrawlStatus::Done)
        ->and($byte->whatsapp_status->value)->toBe('confirmed')
        ->and($byte->whatsapps[0])->toMatchArray(['number' => '5554999000111', 'status' => 'confirmed', 'evidence' => 'https://byteinfo.com.br/contato'])
        ->and(collect($byte->whatsapps)->firstWhere('number', '5554999887766')['status'])->toBe('probable')
        ->and(array_column($byte->socials, 'url'))->toBe(['https://instagram.com/byteinfo']);

    $vtek = Prospect::where('name', 'Vtek Soluções em TI')->first();
    expect($vtek->cnpj_root)->toBeNull()
        ->and($vtek->whatsapp_status->value)->toBe('confirmed')
        ->and($vtek->crawl_status)->toBe(CrawlStatus::Skipped);

    $mei = Prospect::where('cnpj_root', '55666777')->first();
    expect($mei->is_mei)->toBeTrue()
        ->and($mei->name)->toBe('ANTONIO SILVA 12345678900')
        ->and($mei->websites)->toBe([])
        // The accounting firm's e-mail is neither a contact nor a website.
        ->and(array_column($mei->emails, 'address'))->toBe(['antonio@gmail.com']);

    $list = $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/prospects?whatsapp[]=confirmed")->assertOk();
    expect($list->json('data'))->toHaveCount(2);
});

test('a source that fails is a warning, not a failed search', function () {
    config(['prospecting.enabled' => true]);
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'expired');
    $user = prospectingUser();

    Http::fake([
        'servicodados.ibge.gov.br/*' => Http::response(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-52.5, -28.35], [-52.2, -28.12]]]]]]]),
        'api.cnpja.com/*' => Http::response(['message' => 'Unauthorized'], 401),
    ]);
    fakeDuckdb([
        ['id' => 'ov-9', 'name' => 'Loja Sem CNPJ', 'category' => 'computer_store', 'confidence' => 0.5, 'websites' => null, 'socials' => null, 'emails' => null, 'phones' => ['+5554988887777'], 'brand' => null, 'addresses' => [], 'lng' => -52.4, 'lat' => -28.2],
    ]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática',
        'municipality_id' => PASSO_FUNDO,
        'cnaes' => ['4751201'],
        'categories' => ['computer_store'],
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));

    expect($search->status)->toBe(SearchStatus::Completed)
        ->and($search->stats['warnings'])->toBe(['cnpj_unauthorized'])
        ->and($search->prospects()->count())->toBe(1);
});

test('a radius keeps Overture places inside the circle', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    fakeIbgeMesh();
    fakeDuckdb([
        ['id' => 'near', 'name' => 'Perto', 'category' => 'computer_store', 'confidence' => 0.5, 'phones' => ['+5554988887777'], 'addresses' => [], 'lng' => -52.40, 'lat' => -28.26],
        ['id' => 'far', 'name' => 'Longe', 'category' => 'computer_store', 'confidence' => 0.5, 'phones' => ['+5554988886666'], 'addresses' => [], 'lng' => -52.25, 'lat' => -28.14],
    ]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática',
        'municipality_id' => PASSO_FUNDO,
        'categories' => ['computer_store'],
        'radius_km' => 3,
        'center_lat' => -28.26,
        'center_lng' => -52.40,
    ])->assertCreated();

    expect(Prospect::where('prospect_search_id', $response->json('data.id'))->pluck('name')->all())->toBe(['Perto']);
    expect(ProspectSearch::find($response->json('data.id'))->stats['warnings'])->toBe(['cnpj_not_configured']);
});

test('prospects the workspace already knows are marked, and importing skips them', function () {
    $user = prospectingUser(['customers.update', 'leads.view', 'leads.manage']);
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Cliente antigo', 'phone' => '5554988887777', 'status' => 'customer']);

    $search = ProspectSearch::create([
        'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'query' => 'x', 'municipality_id' => PASSO_FUNDO,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => SearchStatus::Completed,
    ]);
    $known = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Conhecida', 'sources' => ['overture'],
        'phones' => [['number' => '5554988887777', 'kind' => 'mobile', 'sources' => ['overture']]], 'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Skipped]);
    $fresh = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Nova Loja', 'sources' => ['cnpj'], 'cnpj' => '11222333000181', 'cnpj_root' => '11222333',
        'category' => 'Informática', 'city' => 'Passo Fundo', 'uf' => 'RS',
        'phones' => [['number' => '5554977776666', 'kind' => 'mobile', 'sources' => ['cnpj']]],
        'whatsapps' => [['number' => '5554977776666', 'status' => 'confirmed', 'sources' => ['website'], 'evidence' => 'https://x.com.br']],
        'websites' => [['url' => 'https://novaloja.com.br', 'domain' => 'novaloja.com.br', 'sources' => ['overture']]],
        'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Done]);

    app(App\Services\Prospecting\KnownProspects::class)->mark($user->tenant_id, [$known, $fresh]);

    expect($known->fresh()->status)->toBe(ProspectStatus::Known)
        ->and($known->fresh()->known)->toMatchArray(['type' => 'customer', 'reason' => 'phone'])
        ->and($fresh->fresh()->status)->toBe(ProspectStatus::New);

    $this->actingAs($user)->postJson('/api/prospecting/prospects/import', ['ids' => [$known->id, $fresh->id]])
        ->assertOk()
        ->assertJsonPath('data.imported', 1)
        ->assertJsonPath('data.skipped', 1);

    // The business becomes a lead, about a customer carrying the number to call.
    $lead = Lead::where('title', 'Nova Loja')->first();
    expect($lead->website)->toBe('https://novaloja.com.br')
        ->and($lead->tax_id)->toBe('11222333000181')
        ->and($lead->phone)->toBe('5554977776666')
        ->and($lead->industry)->toBe('Informática')
        ->and($lead->address)->toBe('Passo Fundo/RS')
        ->and($lead->source)->toBe('prospecting')
        ->and(Company::where('tenant_id', $user->tenant_id)->count())->toBe(0);

    $customer = $lead->customer;
    expect($customer->status->value)->toBe('prospect')
        ->and($customer->source)->toBe('prospecting')
        ->and($customer->phone)->toBe('5554977776666')
        ->and($fresh->fresh()->status)->toBe(ProspectStatus::Imported)
        ->and($fresh->fresh()->lead_id)->toBe($lead->id);

    // A later search finds the same business by its CNPJ, even typed with punctuation.
    $lead->update(['tax_id' => '11.222.333/0001-81', 'phone' => null, 'website' => null]);
    $customer->update(['phone' => null]);
    $again = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Nova Loja Filial', 'sources' => ['cnpj'], 'cnpj' => '11222333000181', 'cnpj_root' => '11222333',
        'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Skipped]);
    app(App\Services\Prospecting\KnownProspects::class)->mark($user->tenant_id, [$again]);
    expect($again->fresh()->known)->toMatchArray(['type' => 'lead', 'id' => $lead->id, 'reason' => 'cnpj']);
});

test('a known prospect names everyone whose portfolio it is in', function () {
    $user = prospectingUser(['leads.view', 'leads.manage']);
    $fabio = CrmFixtures::user(['leads.view'], $user->tenant, 'Fábio');
    $giseli = CrmFixtures::user(['leads.view'], $user->tenant, 'Giseli');
    $other = CrmFixtures::user(['leads.view'], null, 'Estranho');

    // Fábio owns the lead with this CNPJ; Giseli talked to its number on "Comercial".
    $leadCustomer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Ferragem Sul', 'status' => 'prospect']);
    $lead = Lead::create(['tenant_id' => $user->tenant_id, 'customer_id' => $leadCustomer->id, 'title' => 'Ferragem Sul', 'tax_id' => '11.222.333/0001-81', 'owner_user_id' => $fabio->id, 'source' => 'manual']);
    $connection = CrmFixtures::connection($giseli, name: 'Comercial');
    $contact = CrmFixtures::contact($connection, '5554977776666', 'Ferragem');
    CrmFixtures::conversation($contact, $connection, ['user_id' => $giseli->id]);
    // Another workspace's records never show.
    $otherCustomer = Customer::create(['tenant_id' => $other->tenant_id, 'name' => 'Outra', 'status' => 'prospect']);
    Lead::create(['tenant_id' => $other->tenant_id, 'customer_id' => $otherCustomer->id, 'title' => 'Outra', 'tax_id' => '11222333000181', 'owner_user_id' => $other->id, 'source' => 'manual']);

    $search = ProspectSearch::create([
        'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'query' => 'x', 'municipality_id' => PASSO_FUNDO,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => SearchStatus::Completed,
    ]);
    $prospect = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Ferragem Sul', 'sources' => ['cnpj'],
        'cnpj' => '11222333000181', 'cnpj_root' => '11222333',
        'phones' => [['number' => '5554977776666', 'kind' => 'mobile', 'sources' => ['cnpj']]],
        'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Skipped]);
    $fresh = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Nova', 'sources' => ['overture'],
        'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Skipped]);

    app(App\Services\Prospecting\KnownProspects::class)->mark($user->tenant_id, [$prospect, $fresh]);

    // The first match is still the strongest one; every record is kept.
    expect($prospect->fresh()->known)->toMatchArray(['type' => 'lead', 'id' => $lead->id, 'reason' => 'cnpj'])
        ->and($prospect->fresh()->known['matches'])->toBe([['type' => 'lead', 'id' => $lead->id], ['type' => 'customer', 'id' => $contact->customer_id]]);

    $response = $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/prospects")->assertOk();
    $rows = collect($response->json('data'))->keyBy('name');

    expect($rows['Ferragem Sul']['portfolio'])->toBe([
        'users' => [
            ['id' => $fabio->id, 'name' => 'Fábio', 'role' => 'owner'],
            ['id' => $giseli->id, 'name' => 'Giseli', 'role' => 'attendant'],
        ],
        'connections' => [['id' => $connection->id, 'name' => 'Comercial']],
    ])->and($rows['Nova']['portfolio'])->toBeNull();

    $this->actingAs($user)->getJson("/api/prospecting/prospects/{$prospect->id}")
        ->assertOk()
        ->assertJsonPath('data.portfolio.users.0.name', 'Fábio');

    // Read when served: the lead changing hands changes the label.
    $lead->update(['owner_user_id' => $giseli->id]);
    $this->actingAs($user)->getJson("/api/prospecting/prospects/{$prospect->id}")
        ->assertJsonPath('data.portfolio.users', [['id' => $giseli->id, 'name' => 'Giseli', 'role' => 'owner']]);
});

test('prospects marked before every match was kept still name their owner', function () {
    $user = prospectingUser();
    $fabio = CrmFixtures::user(['leads.view'], $user->tenant, 'Fábio');
    $customer = Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Cliente', 'status' => 'customer', 'owner_user_id' => $fabio->id]);
    $search = ProspectSearch::create([
        'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'query' => 'x', 'municipality_id' => PASSO_FUNDO,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => SearchStatus::Completed,
    ]);
    $prospect = Prospect::create(['tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'name' => 'Antiga', 'sources' => ['overture'],
        'known' => ['type' => 'customer', 'id' => $customer->id, 'name' => 'Cliente', 'reason' => 'phone', 'value' => '5554988887777'],
        'status' => ProspectStatus::Known, 'crawl_status' => CrawlStatus::Skipped]);

    $this->actingAs($user)->getJson("/api/prospecting/prospects/{$prospect->id}")
        ->assertOk()
        ->assertJsonPath('data.portfolio', ['users' => [['id' => $fabio->id, 'name' => 'Fábio', 'role' => 'owner']], 'connections' => []]);
});

test('searches are the workspace\'s own, need a city and something to search, and stop when switched off', function () {
    $user = prospectingUser();
    $stranger = prospectingUser();

    $this->actingAs($user)->postJson('/api/prospecting/searches', ['query' => 'x', 'municipality_id' => PASSO_FUNDO, 'cnaes' => ['4751201']])
        ->assertStatus(503);

    config(['prospecting.enabled' => true]);
    $this->actingAs($user)->postJson('/api/prospecting/searches', ['query' => 'x', 'municipality_id' => 1, 'cnaes' => ['9999999']])
        ->assertJsonValidationErrors(['municipality_id', 'cnaes.0']);
    $this->actingAs($user)->postJson('/api/prospecting/searches', ['query' => 'x', 'municipality_id' => PASSO_FUNDO])
        ->assertJsonValidationErrors(['cnaes']);

    $search = ProspectSearch::create([
        'tenant_id' => $stranger->tenant_id, 'user_id' => $stranger->id, 'query' => 'x', 'municipality_id' => PASSO_FUNDO,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => SearchStatus::Completed,
    ]);
    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}")->assertNotFound();

    $noPermission = CrmFixtures::user(CrmFixtures::EDITOR);
    $this->actingAs($noPermission)->getJson('/api/prospecting/searches')->assertForbidden();
});

test('the pickers search CNAEs, map categories and cities by any word', function () {
    $user = prospectingUser();

    expect(collect($this->actingAs($user)->getJson('/api/prospecting/cnaes?q=informatica varejista')->json('data'))->pluck('id'))->toContain('4751201')
        ->and(collect($this->actingAs($user)->getJson('/api/prospecting/categories?q=computer store')->json('data'))->pluck('id'))->toContain('computer_store')
        ->and($this->actingAs($user)->getJson('/api/prospecting/municipalities?q=passo fundo')->json('data.0'))->toBe(['id' => PASSO_FUNDO, 'name' => 'Passo Fundo', 'uf' => 'RS']);
});

test('a search charges its cap up front and gives back what it did not deliver', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    Setting::set(ProspectingConfig::KEY_PRICE_CENTS, '10');
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'cnpja-key');
    fundWallet($user, 1000);
    Customer::create(['tenant_id' => $user->tenant_id, 'name' => 'Já cliente', 'phone' => '5554991000000', 'status' => 'customer']);

    fakeRegister([
        cnpjOffice('11222333000181'),
        cnpjOffice('55666777000108', ['tradeName' => 'Cliente Antigo', 'phones' => [['number' => '+5554991000000', 'type' => ['code' => 'MOBILE']]], 'emails' => []]),
    ]);
    fakeDuckdb([]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática', 'municipality_id' => PASSO_FUNDO, 'cnaes' => ['4751201'], 'max_results' => 50,
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));

    // 50 × R$ 0,10 charged; one new business delivered, the customer is not billed.
    expect($search->charged_cents)->toBe(500)
        ->and($search->billed_count)->toBe(1)
        ->and($search->refunded_cents)->toBe(490)
        ->and(CreditWallet::where('tenant_id', $user->tenant_id)->value('balance_cents'))->toBe(990)
        ->and(CreditTransaction::where('reference', 'prospecting:search:'.$search->id)->value('amount_cents'))->toBe(-500)
        ->and(CreditTransaction::where('reference', 'reversal:prospecting:search:'.$search->id)->value('amount_cents'))->toBe(490);

    $response->assertJsonPath('data.billing.price_cents', 10);
});

test('a balance that does not cover the cap stops the search before anything exists', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    Setting::set(ProspectingConfig::KEY_PRICE_CENTS, '10');
    fundWallet($user, 300);

    $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática', 'municipality_id' => PASSO_FUNDO, 'categories' => ['computer_store'], 'max_results' => 100,
    ])->assertStatus(422)
        ->assertJsonPath('code', 'insufficient_credit')
        ->assertJsonPath('required_cents', 1000)
        ->assertJsonPath('shortfall_cents', 700);

    expect(ProspectSearch::count())->toBe(0);

    $this->actingAs($user)->getJson('/api/prospecting/meta')
        ->assertJsonPath('data.price_cents', 10)
        ->assertJsonPath('data.balance_cents', 300);
});

test('a search that finds nothing at all is refunded in full', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    Setting::set(ProspectingConfig::KEY_PRICE_CENTS, '10');
    fundWallet($user, 1000);
    Http::fake(['servicodados.ibge.gov.br/*' => Http::response([], 500)]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática', 'municipality_id' => PASSO_FUNDO, 'categories' => ['computer_store'], 'max_results' => 40,
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));

    expect($search->status)->toBe(SearchStatus::Failed)
        ->and($search->refunded_cents)->toBe(400)
        ->and(CreditWallet::where('tenant_id', $user->tenant_id)->value('balance_cents'))->toBe(1000);
});

test('there is no daily cap on searches, and the workspace picks how many businesses', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    fakeIbgeMesh();
    fakeDuckdb([]);

    foreach (range(1, 25) as $i) {
        // A second apart, as a person works — the platform's general
        // per-second flood stop is not what this is about.
        $this->travel(2)->seconds();

        $this->actingAs($user)->postJson('/api/prospecting/searches', [
            'query' => "busca {$i}", 'municipality_id' => PASSO_FUNDO, 'categories' => ['computer_store'], 'max_results' => 2000,
        ])->assertCreated();
    }

    expect(ProspectSearch::count())->toBe(25)
        ->and(ProspectSearch::first()->max_results)->toBe(2000);
});

test('map categories are found by their Portuguese name', function () {
    $user = prospectingUser();

    $ids = fn (string $q) => collect($this->actingAs($user)->getJson('/api/prospecting/categories?q='.urlencode($q))->json('data'))->pluck('id')->all();

    expect($ids('padaria')[0])->toBe('bakery')
        ->and($ids('loja de informatica'))->toContain('computer_store')
        ->and($ids('clínica odontológica'))->toContain('dental_clinic')
        ->and($ids('computer store'))->toContain('computer_store');
});

test('CNPJá is read page by page with its cursor, and no further than the businesses asked for', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'cnpja-key');
    fakeIbgeMesh();
    fakeDuckdb([]);

    $first = array_map(fn (int $i) => cnpjOffice(sprintf('%08d0001%02d', 10000000 + $i, $i), ['tradeName' => "Loja {$i}"]), range(1, 10));
    $second = array_map(fn (int $i) => cnpjOffice(sprintf('%08d0001%02d', 10000000 + $i, $i), ['tradeName' => "Loja {$i}"]), range(11, 20));

    Http::fake([
        'servicodados.ibge.gov.br/*' => Http::response(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[-52.5, -28.35], [-52.2, -28.12]]]]]]]),
        'api.cnpja.com/v2/establishments?cursor=page-2' => Http::response(cnpjPage($second, 'page-3', 500)),
        'api.cnpja.com/v2/establishments*' => Http::response(cnpjPage($first, 'page-2', 500)),
    ]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática', 'municipality_id' => PASSO_FUNDO, 'cnaes' => ['4751201'], 'max_results' => 15,
        'include_secondary' => true, 'exclude_mei' => true, 'head_only' => true,
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));
    $sent = Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_contains($r->url(), 'cnpja'))->values();

    // Two pages: the first asks for 15 with the filters, the second only the cursor;
    // with 15 businesses in hand the third page (page-3) is never paid for.
    expect($sent)->toHaveCount(2)
        ->and($sent[0]['limit'])->toBe(15)
        ->and($sent[0]['economicActivities.code.some'])->toBe('4751201')
        ->and($sent[0]['type.code.in'])->toBe('HEAD')
        ->and($sent[0]['company.taxRegime.type.code.in'])->not->toContain('SIMEI')
        ->and($sent[1]->data())->toBe(['cursor' => 'page-2'])
        ->and($search->prospects()->count())->toBe(15)
        ->and($search->stats['cnpj_total'])->toBe(500)
        // Read against kept: both pages were billed in full (20 cached
        // queries), five of those records were dropped past the cap.
        ->and($search->stats['cnpj_records'])->toBe(20)
        ->and($search->stats['cnpj_queries'])->toBe(20)
        ->and($search->stats['cnpj_places'])->toBe(15)
        ->and($search->stats['cnpj_businesses'])->toBe(15);
});

test('an empty CNPJá page still costs one cached query', function () {
    config(['prospecting.enabled' => true]);
    $user = prospectingUser();
    Setting::set(ProspectingConfig::KEY_CNPJA_API_KEY, 'cnpja-key');
    fakeDuckdb([]);
    fakeRegister([]);

    $response = $this->actingAs($user)->postJson('/api/prospecting/searches', [
        'query' => 'informática', 'municipality_id' => PASSO_FUNDO, 'cnaes' => ['4751201'],
    ])->assertCreated();

    $search = ProspectSearch::find($response->json('data.id'));

    expect($search->stats['cnpj_records'])->toBe(0)
        ->and($search->stats['cnpj_queries'])->toBe(1);
});

test('a running search reports the websites read so far, and the map gets every business the list keeps', function () {
    $user = prospectingUser();
    $stranger = prospectingUser();
    $search = ProspectSearch::create([
        'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'query' => 'x', 'municipality_id' => PASSO_FUNDO,
        'municipality_name' => 'Passo Fundo', 'uf' => 'RS', 'max_results' => 50, 'status' => SearchStatus::Enriching,
    ]);
    $row = fn (array $attrs) => Prospect::create([
        'tenant_id' => $user->tenant_id, 'prospect_search_id' => $search->id, 'sources' => ['cnpj'],
        'status' => ProspectStatus::New, 'crawl_status' => CrawlStatus::Skipped, ...$attrs,
    ]);

    $row(['name' => 'Bravo Odonto', 'lat' => -28.26, 'lng' => -52.40, 'crawl_status' => CrawlStatus::Done, 'whatsapp_status' => 'confirmed']);
    $row(['name' => 'Alfa Dental', 'lat' => -28.25, 'lng' => -52.41, 'crawl_status' => CrawlStatus::Pending]);
    $row(['name' => 'Charlie Sorriso', 'lat' => -28.27, 'lng' => -52.39, 'crawl_status' => CrawlStatus::Skipped, 'crawl_error' => 'robots', 'whatsapp_status' => 'probable']);
    $row(['name' => 'Delta sem mapa', 'status' => ProspectStatus::Known]);

    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}")
        ->assertOk()
        ->assertJsonPath('progress.prospects', 4)
        ->assertJsonPath('progress.websites', 3)
        ->assertJsonPath('progress.websites_read', 2)
        ->assertJsonPath('progress.whatsapp_confirmed', 1)
        ->assertJsonPath('progress.whatsapp_probable', 1)
        ->assertJsonPath('progress.known', 1)
        ->assertJsonPath('area', null);

    // The city's box, once a search has cached it, frames the map.
    Illuminate\Support\Facades\Cache::forever('prospecting:municipality-box:'.PASSO_FUNDO, [-52.5, -28.35, -52.3, -28.15]);
    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}")->assertJsonPath('area', [-52.5, -28.35, -52.3, -28.15]);

    // The map: every business with coordinates, under the list's filters.
    $points = $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/points")->assertOk()->json('data');
    expect(collect($points)->pluck('name')->all())->toBe(['Bravo Odonto', 'Alfa Dental', 'Charlie Sorriso'])
        ->and($points[0])->toMatchArray(['lat' => -28.26, 'lng' => -52.4, 'whatsapp_status' => 'confirmed', 'status' => 'new']);

    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/points?whatsapp[]=probable")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Charlie Sorriso');

    // The list can be read by name as well as by reach.
    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/prospects?sort=name")
        ->assertJsonPath('data.0.name', 'Alfa Dental');
    $this->actingAs($user)->getJson("/api/prospecting/searches/{$search->id}/prospects")
        ->assertJsonPath('data.0.name', 'Bravo Odonto');

    $this->actingAs($stranger)->getJson("/api/prospecting/searches/{$search->id}/points")->assertNotFound();
});
