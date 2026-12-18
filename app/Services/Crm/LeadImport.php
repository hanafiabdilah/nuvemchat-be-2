<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomerStatus;
use App\Enums\Crm\LeadStatus;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadGroup;
use App\Models\User;
use App\Services\Catalog\PriceParser;
use App\Services\Prospecting\WebLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Leads from a spreadsheet: the businesses (or people) somebody might sell
 * to, before anyone has talked to them. SpreadsheetImport has the steps.
 *
 * A lead is always about a customer — the person conversations, tasks and
 * campaigns reach — so each new lead comes with one, as prospecting does: the
 * customer already in the CRM with that phone or e-mail, or a new one with
 * status "prospect". Nobody is messaged.
 *
 * A row is the same lead as one already in the CRM when it shares its tax id
 * (CNPJ, NPWP — compared as digits), website domain, phone or e-mail; that
 * lead is then filled in, overwritten or left alone. The customer of an
 * existing lead is not touched.
 *
 * Groups are named in a column (made when the workspace has none by that
 * name), or the whole file goes to the group it was imported from.
 */
final class LeadImport extends SpreadsheetImport
{
    public const FIELDS = [
        'title', 'contact_name', 'phone', 'email', 'website', 'tax_id', 'address', 'industry',
        'status', 'source', 'value', 'group', 'owner', 'description',
    ];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly LeadService $leads,
    ) {}

    public function entity(): string
    {
        return 'lead';
    }

    public function fields(): array
    {
        return self::FIELDS;
    }

    protected function requiredField(): string
    {
        return 'title';
    }

    protected function nameFields(): array
    {
        return ['title', 'contact_name'];
    }

    protected function headerWords(): array
    {
        return [
            'tax_id' => ['cnpj', 'cpf', 'npwp', 'nik', 'nif', 'tax', 'documento', 'doc'],
            'website' => ['site', 'website', 'web', 'url', 'homepage', 'situs', 'pagina'],
            'email' => ['email', 'mail', 'surel', 'e-mail'],
            'phone' => ['hp', 'telepon', 'telp', 'phone', 'whatsapp', 'wa', 'nomor', 'no', 'mobile', 'ponsel', 'telefone', 'celular', 'fone', 'numero', 'zap'],
            'value' => ['valor', 'value', 'nilai', 'ticket', 'orcamento', 'budget', 'potencial'],
            'status' => ['status', 'situacao', 'etapa', 'tahap', 'stage'],
            'source' => ['sumber', 'source', 'asal', 'origem', 'fonte', 'canal', 'channel'],
            'owner' => ['owner', 'penanggung', 'sales', 'operator', 'agent', 'responsavel', 'vendedor', 'atendente', 'consultor'],
            'group' => ['grupo', 'group', 'grup', 'kelompok', 'lista', 'list'],
            'industry' => ['segmento', 'setor', 'ramo', 'industry', 'industri', 'bidang', 'nicho', 'atividade', 'cnae', 'categoria', 'category', 'kategori'],
            'address' => ['endereco', 'address', 'alamat', 'logradouro', 'rua'],
            'description' => ['observacao', 'observacoes', 'obs', 'descricao', 'description', 'notes', 'nota', 'notas', 'catatan', 'keterangan', 'deskripsi', 'comentario', 'comentarios'],
            'contact_name' => ['contato', 'contact', 'kontak', 'pessoa', 'person', 'pic', 'decisor'],
            'title' => ['empresa', 'company', 'perusahaan', 'usaha', 'razao', 'fantasia', 'negocio', 'business', 'estabelecimento', 'loja', 'toko', 'lead', 'prospect', 'prospecto', 'nome', 'name', 'nama', 'cliente', 'customer'],
        ];
    }

    protected function begin(User $actor, array $options): array
    {
        return $this->common($actor, $options) + [
            'groups' => LeadGroup::query()->where('tenant_id', $actor->tenant_id)->get(['id', 'name'])->keyBy(fn ($g) => mb_strtolower($g->name)),
            // The group the file was imported from: every row goes there.
            'group' => isset($options['group_id']) ? LeadGroup::query()->where('tenant_id', $actor->tenant_id)->find($options['group_id']) : null,
        ];
    }

    protected function prepare(User $actor, array $row, array $run): array
    {
        $notes = [];
        $title = trim((string) ($row['title'] ?? ''));

        if ($title === '') {
            return ['error' => __('crm.import.lead_name_empty'), 'name' => null, 'notes' => [], 'values' => []];
        }

        $lead = ['title' => Str::limit($title, 255, '')];
        $values = [];

        foreach (['address' => 1000, 'industry' => 255, 'description' => 5000, 'source' => 40, 'tax_id' => 32] as $field => $max) {
            if (filled($row[$field] ?? null)) {
                $lead[$field] = Str::limit(trim((string) $row[$field]), $max, '');
            }
        }

        if (filled($row['phone'] ?? null) && ($phone = $this->phone((string) $row['phone'], $run, $notes))) {
            $lead['phone'] = $values['phone'] = $phone;
        }

        if (filled($row['email'] ?? null) && ($email = $this->email((string) $row['email'], $run, $notes))) {
            $lead['email'] = $values['email'] = $email;
        }

        if (filled($row['website'] ?? null)) {
            $site = trim((string) $row['website']);
            $site = preg_match('#^[a-z][a-z0-9+.-]*://#i', $site) ? $site : 'https://'.$site;

            if (filter_var($site, FILTER_VALIDATE_URL) && mb_strlen($site) <= 255) {
                $lead['website'] = $values['website'] = $site;
            } else {
                $notes[] = __('crm.import.invalid_website', ['value' => $row['website']]);
            }
        }

        if (filled($row['status'] ?? null)) {
            $status = self::status((string) $row['status']);

            if ($status) {
                $lead['status'] = $values['status'] = $status;
            } else {
                $notes[] = __('crm.import.unknown_status', ['value' => $row['status']]);
            }
        }

        if (filled($row['value'] ?? null)) {
            $cents = PriceParser::cents((string) $row['value']);

            if ($cents !== null) {
                $lead['value_cents'] = $values['value'] = $cents;
            } else {
                $notes[] = __('crm.import.invalid_value', ['value' => $row['value']]);
            }
        }

        if ($run['group']) {
            $lead['group'] = $values['group'] = $run['group']->name;
        } elseif (filled($row['group'] ?? null)) {
            $lead['group'] = $values['group'] = Str::limit(trim((string) $row['group']), 255, '');
        }

        if (filled($row['owner'] ?? null)) {
            $owner = $this->owner((string) $row['owner'], $run);

            if ($owner) {
                $lead['owner_user_id'] = $owner->id;
                $values['owner'] = $owner->name;
            } else {
                $notes[] = __('crm.import.unknown_owner', ['value' => $row['owner']]);
            }
        }

        $custom = $this->customValues($row, $run, $notes);

        foreach ($custom as $key => $value) {
            $values['custom.'.$key] = $value;
        }

        $contact = trim((string) ($row['contact_name'] ?? ''));

        return [
            'name' => Str::limit($title, 80),
            'lead' => $lead,
            'custom' => $custom,
            // Who the conversations are with: the contact person, else the business.
            'person' => Str::limit($contact !== '' ? $contact : $title, 255, ''),
            'notes' => $notes,
            'values' => $values,
        ];
    }

    protected function notices(array $drafts, array $run): array
    {
        // Groups named in the file that the workspace does not have yet: said
        // once above the rows, not on each of them.
        $new = [];

        foreach ($drafts as $draft) {
            $name = $draft['lead']['group'] ?? null;

            if ($name !== null && ! $run['group'] && ! isset($run['groups'][mb_strtolower($name)])) {
                $new[mb_strtolower($name)] ??= $name;
            }
        }

        return $new === [] ? [] : [trans_choice('crm.import.new_groups', count($new), ['names' => implode(', ', array_values($new))])];
    }

    protected function claims(array $draft): array
    {
        return [
            'leads' => self::leadKeys($draft['lead']['tax_id'] ?? null, $draft['lead']['website'] ?? null, $draft['lead']['phone'] ?? null, $draft['lead']['email'] ?? null),
            'customers' => CustomerImport::customerKeys($draft['lead']['phone'] ?? null, $draft['lead']['email'] ?? null),
        ];
    }

    protected function load(User $actor, array $drafts, array &$run): void
    {
        CustomerImport::loadCustomers($actor, array_map(fn ($draft) => [$draft['lead']['phone'] ?? null, $draft['lead']['email'] ?? null], $drafts), $run);

        $wanted = [];

        foreach ($drafts as $draft) {
            foreach ($this->claims($draft)['leads'] as $key) {
                $wanted[$key] = true;
            }
        }

        $run['index']['leads'] ??= [];

        if ($wanted === []) {
            return;
        }

        $phones = array_map(fn ($key) => substr($key, 2), array_filter(array_keys($wanted), fn ($key) => str_starts_with($key, 'p:')));
        $emails = array_map(fn ($key) => substr($key, 2), array_filter(array_keys($wanted), fn ($key) => str_starts_with($key, 'e:')));
        $byTax = array_filter(array_keys($wanted), fn ($key) => str_starts_with($key, 't:')) !== [];
        $bySite = array_filter(array_keys($wanted), fn ($key) => str_starts_with($key, 'w:')) !== [];

        // A tax id or website is typed with punctuation, so it is read here; the rest match in the query.
        $found = Lead::query()
            ->where('tenant_id', $actor->tenant_id)
            ->where(function ($q) use ($phones, $emails, $byTax, $bySite) {
                $q->whereRaw('1 = 0');
                foreach (array_chunk($phones, 500) as $chunk) {
                    $q->orWhereIn('phone', $chunk);
                }
                foreach (array_chunk($emails, 500) as $chunk) {
                    $q->orWhereIn('email', $chunk);
                }
                if ($byTax) {
                    $q->orWhereNotNull('tax_id');
                }
                if ($bySite) {
                    $q->orWhereNotNull('website');
                }
            })
            ->get();

        $visible = array_flip(Lead::query()->whereIn('crm_leads.id', $found->pluck('id'))->visibleTo($actor)->pluck('crm_leads.id')->all());

        foreach ($found as $lead) {
            $keys = array_values(array_filter(
                self::leadKeys($lead->tax_id, $lead->website, $lead->phone, $lead->email),
                fn ($key) => isset($wanted[$key]),
            ));

            if ($keys !== []) {
                self::indexAdd($run, 'leads', $keys, ['model' => $lead, 'visible' => isset($visible[$lead->id]), 'line' => null]);
            }
        }
    }

    /** @return list<string> */
    private static function leadKeys(?string $taxId, ?string $website, ?string $phone, ?string $email): array
    {
        $keys = self::phoneKeys([$phone]);

        if ($email) {
            $keys[] = 'e:'.mb_strtolower($email);
        }

        $digits = preg_replace('/\D/', '', (string) $taxId);

        // Short numbers are not an identity — "1", "123".
        if (strlen((string) $digits) >= 8) {
            $keys[] = 't:'.$digits;
        }

        if ($website) {
            $url = str_contains($website, '://') ? $website : 'https://'.$website;

            // A page on Instagram or a link-in-bio is not the business's own domain.
            if (WebLinks::classify($url) === WebLinks::SITE && ($domain = WebLinks::businessDomain($url))) {
                $keys[] = 'w:'.$domain;
            }
        }

        return $keys;
    }

    protected function decide(User $actor, array $draft, string $onMatch, array $run): array
    {
        $plan = ['changes' => [], 'notes' => [], 'match' => null];
        $claims = $this->claims($draft);
        $found = self::indexFind($run, 'leads', $claims['leads']);

        if ($found && $found['model'] === null) {
            return ['status' => 'duplicate', 'duplicate_of' => $found['line'], 'notes' => [__('crm.import.repeated', ['row' => $found['line']])]] + $plan;
        }

        if ($found && ! $found['visible']) {
            return ['status' => 'skip', 'notes' => [__('crm.import.lead_no_access')]] + $plan;
        }

        if (! $found) {
            // The person to talk to: one the CRM already has, or a new one.
            $person = self::indexFind($run, 'customers', $claims['customers']);

            if ($person && $person['model'] === null) {
                return ['status' => 'duplicate', 'duplicate_of' => $person['line'], 'notes' => [__('crm.import.repeated', ['row' => $person['line']])]] + $plan;
            }

            if ($person && ! $person['visible']) {
                return ['status' => 'skip', 'notes' => [__('crm.import.matched_no_access')]] + $plan;
            }

            if ($person) {
                $plan['customer'] = ['id' => $person['model']->id, 'name' => $person['model']->name];
                $plan['notes'][] = __('crm.import.lead_existing_customer', ['name' => $person['model']->name]);
            }

            return ['status' => 'create'] + $plan;
        }

        /** @var Lead $existing */
        $existing = $found['model'];
        $plan['match'] = ['id' => $existing->id, 'name' => $existing->title];

        if ($onMatch === 'skip') {
            return ['status' => 'unchanged', 'notes' => [__('crm.import.lead_matched_skipped', ['name' => $existing->title])]] + $plan;
        }

        $current = [
            'title' => $existing->title, 'phone' => $existing->phone, 'email' => $existing->email, 'website' => $existing->website,
            'tax_id' => $existing->tax_id, 'address' => $existing->address, 'industry' => $existing->industry,
            'status' => $existing->status?->value, 'source' => $existing->source, 'value' => $existing->value_cents,
            'group' => $existing->group_id ? LeadGroup::query()->whereKey($existing->group_id)->value('name') : null,
            'owner' => $existing->owner_user_id, 'description' => $existing->description,
        ];
        $wanted = $draft['lead'];
        $wanted['value'] = $wanted['value_cents'] ?? null;
        $wanted['owner'] = $wanted['owner_user_id'] ?? null;
        unset($wanted['value_cents'], $wanted['owner_user_id']);
        $wanted = array_filter($wanted, fn ($value) => $value !== null);

        // A converted lead is closed: its status stays.
        if ($existing->status === LeadStatus::Converted) {
            unset($wanted['status']);
        }

        $changes = $onMatch === 'overwrite'
            ? array_filter($wanted, fn ($value, $key) => mb_strtolower((string) $current[$key]) !== mb_strtolower((string) $value), ARRAY_FILTER_USE_BOTH)
            : array_filter($wanted, fn ($value, $key) => blank($current[$key]), ARRAY_FILTER_USE_BOTH);

        // Recognised by tax id, phone or site: never renamed to a variant of
        // itself unless the person chose to overwrite.
        if ($onMatch !== 'overwrite') {
            unset($changes['title']);
        }

        $customChanges = $onMatch === 'overwrite'
            ? array_filter($draft['custom'], fn ($value, $key) => ($existing->custom_fields[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)
            : array_filter($draft['custom'], fn ($value, $key) => blank($existing->custom_fields[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        $plan['update'] = $changes;
        $plan['update_custom'] = $customChanges;
        $plan['changes'] = [...array_keys($changes), ...array_map(fn ($key) => 'custom.'.$key, array_keys($customChanges))];

        return ['status' => $plan['changes'] !== [] ? 'update' : 'unchanged'] + $plan;
    }

    protected function write(User $actor, array $draft, array $plan, string $onMatch, array &$run): string
    {
        $claims = $this->claims($draft);

        if ($plan['status'] === 'create') {
            [$lead, $customer] = DB::transaction(function () use ($actor, $draft, $plan, $run) {
                $customer = isset($plan['customer'])
                    ? Customer::query()->findOrFail($plan['customer']['id'])
                    : $this->customers->create($actor, array_filter([
                        'name' => $draft['person'],
                        'phone' => $draft['lead']['phone'] ?? null,
                        'email' => $draft['lead']['email'] ?? null,
                        'status' => CustomerStatus::Prospect->value,
                        'source' => $draft['lead']['source'] ?? 'import',
                        'owner_user_id' => $draft['lead']['owner_user_id'] ?? null,
                    ], fn ($value) => $value !== null), $run['connection']);

                if (isset($plan['customer']) && $run['connection']) {
                    $this->customers->placeOnConnection($customer, $actor, $run['connection'], replace: false);
                }

                $lead = $this->leads->createFor($actor, $customer, $this->leadData($actor->tenant_id, [
                    ...$draft['lead'],
                    'source' => $draft['lead']['source'] ?? 'import',
                ], $draft['custom'], creating: true), stampsContact: false);

                // The customer only when this row made it: one who was
                // already here is not the import's to take back.
                $this->markImported($lead, $run);

                if (! isset($plan['customer'])) {
                    $this->markImported($customer, $run);
                }

                return [$lead, $customer];
            });

            self::indexAdd($run, 'leads', $claims['leads'], ['model' => $lead, 'visible' => true, 'line' => null]);
            self::indexAdd($run, 'customers', $claims['customers'], ['model' => $customer, 'visible' => true, 'line' => null]);

            return 'created';
        }

        $data = $this->leadData($actor->tenant_id, $plan['update'] ?? [], $plan['update_custom'] ?? [], creating: false);

        if ($data === []) {
            return 'unchanged';
        }

        $this->leads->update(Lead::query()->findOrFail($plan['match']['id']), $actor, $data, stampsContact: false);

        return 'updated';
    }

    /**
     * What LeadService takes, checked the way the lead form is: a row it
     * refuses is skipped with the reason.
     *
     * @param  array<string, mixed>  $fields  import fields (group, value, owner) or lead columns
     * @param  array<string, mixed>  $custom
     * @return array<string, mixed>
     */
    private function leadData(int $tenantId, array $fields, array $custom, bool $creating): array
    {
        $renamed = ['group' => 'group_name', 'value' => 'value_cents', 'owner' => 'owner_user_id'];
        $data = [];

        foreach ($fields as $field => $value) {
            $data[$renamed[$field] ?? $field] = $value;
        }

        if ($custom !== []) {
            $data['custom_fields'] = $custom;
        }

        if ($data === []) {
            return [];
        }

        return $this->leads->validate($tenantId, $data, creating: $creating);
    }

    private static function status(string $value): ?string
    {
        $value = Str::lower(Str::ascii(trim($value)));
        $words = [
            LeadStatus::New->value => ['new', 'baru', 'novo', 'nova', 'aberto', 'open'],
            LeadStatus::Contacted->value => ['contacted', 'contatado', 'contactado', 'contatada', 'em contato', 'dihubungi', 'sudah dihubungi'],
            LeadStatus::Qualified->value => ['qualified', 'qualificado', 'qualificada', 'terkualifikasi', 'potensial'],
            LeadStatus::Disqualified->value => ['disqualified', 'desqualificado', 'desqualificada', 'descartado', 'descartada', 'perdido', 'perdida', 'lost', 'tidak lolos', 'gugur'],
        ];

        foreach ($words as $status => $list) {
            if (in_array($value, $list, true)) {
                return $status;
            }
        }

        return null;
    }
}
