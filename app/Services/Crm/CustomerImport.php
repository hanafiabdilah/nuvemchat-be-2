<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomerStatus;
use App\Models\Customer;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Customers from a spreadsheet or an address book (SpreadsheetImport has the
 * steps: preview, review, commit).
 *
 * A row is matched to an existing customer by phone or e-mail — the same two
 * identities the automatic recognition trusts, never the name — and then
 * either filled in (only what is empty), overwritten, or left alone. New rows
 * become customers with source "import"; when that person later writes in from
 * the same phone or e-mail, they are recognised as this customer.
 *
 * An address book — a phone's .vcf, or what Google Contacts exports — is read
 * by ContactBook into the same table first, so it is mapped, matched and
 * reviewed like any spreadsheet.
 *
 * A file can be imported into a connection: everyone on it sees these
 * customers, who have no conversation yet to say so (ContactAccess). It is one
 * choice for the whole file, not a column, and it comes on top of the person
 * in charge.
 *
 * Tags live on a customer's channel contacts, so they can only be put on
 * customers who already have one; anything that cannot be applied is noted on
 * the row, never silently dropped.
 */
final class CustomerImport extends SpreadsheetImport
{
    public const FIELDS = ['name', 'phone', 'email', 'job_title', 'status', 'source', 'owner', 'tags'];

    public function __construct(private CustomerService $customers) {}

    public function entity(): string
    {
        return 'customer';
    }

    public function fields(): array
    {
        return self::FIELDS;
    }

    protected function requiredField(): string
    {
        return 'name';
    }

    protected function headerWords(): array
    {
        return [
            'phone' => ['hp', 'telepon', 'telp', 'phone', 'whatsapp', 'wa', 'nomor', 'no', 'mobile', 'ponsel', 'telefone', 'celular', 'fone', 'numero', 'zap'],
            'email' => ['email', 'mail', 'surel', 'e-mail'],
            'job_title' => ['jabatan', 'title', 'posisi', 'position', 'job', 'role', 'cargo', 'funcao'],
            'status' => ['status', 'situacao'],
            'source' => ['sumber', 'source', 'asal', 'channel', 'origem', 'fonte', 'canal'],
            'owner' => ['pic', 'owner', 'penanggung', 'sales', 'operator', 'agent', 'responsavel', 'vendedor', 'atendente'],
            'tags' => ['tag', 'tags', 'label', 'labels', 'kategori', 'etiqueta', 'etiquetas', 'categoria'],
            'name' => ['nama', 'name', 'pelanggan', 'customer', 'kontak', 'contact', 'nome', 'cliente', 'contato'],
        ];
    }

    protected function begin(User $actor, array $options): array
    {
        return $this->common($actor, $options) + [
            'tags' => Tag::query()->where('tenant_id', $actor->tenant_id)->get(['id', 'name'])->keyBy(fn ($t) => mb_strtolower($t->name)),
        ];
    }

    protected function prepare(User $actor, array $row, array $run): array
    {
        $notes = [];
        $name = trim((string) ($row['name'] ?? ''));

        if ($name === '') {
            return ['error' => __('crm.import.name_empty'), 'name' => null, 'notes' => [], 'values' => []];
        }

        $fields = ['name' => Str::limit($name, 255, '')];
        $values = [];

        foreach (['job_title', 'source'] as $field) {
            if (filled($row[$field] ?? null)) {
                $fields[$field] = trim((string) $row[$field]);
            }
        }

        if (filled($row['phone'] ?? null) && ($phone = $this->phone((string) $row['phone'], $run, $notes))) {
            $fields['phone'] = $values['phone'] = $phone;
        }

        if (filled($row['email'] ?? null) && ($email = $this->email((string) $row['email'], $run, $notes))) {
            $fields['email'] = $values['email'] = $email;
        }

        if (filled($row['status'] ?? null)) {
            $status = self::status((string) $row['status']);

            if ($status) {
                $fields['status'] = $values['status'] = $status;
            } else {
                $notes[] = __('crm.import.unknown_status', ['value' => $row['status']]);
            }
        }

        if (filled($row['owner'] ?? null)) {
            $owner = $this->owner((string) $row['owner'], $run);

            if ($owner) {
                $fields['owner_user_id'] = $owner->id;
                $values['owner'] = $owner->name;
            } else {
                $notes[] = __('crm.import.unknown_owner', ['value' => $row['owner']]);
            }
        }

        $custom = $this->customValues($row, $run, $notes);

        foreach ($custom as $key => $value) {
            $values['custom.'.$key] = $value;
        }

        return [
            'name' => Str::limit($name, 80),
            'fields' => $fields,
            'custom' => $custom,
            'tags' => filled($row['tags'] ?? null) ? (string) $row['tags'] : null,
            'notes' => $notes,
            'values' => $values,
        ];
    }

    protected function claims(array $draft): array
    {
        return ['customers' => self::customerKeys($draft['fields']['phone'] ?? null, $draft['fields']['email'] ?? null)];
    }

    protected function load(User $actor, array $drafts, array &$run): void
    {
        self::loadCustomers($actor, array_map(fn ($draft) => [$draft['fields']['phone'] ?? null, $draft['fields']['email'] ?? null], $drafts), $run);
    }

    /**
     * The customers with these phones and e-mails, into `$run['index']['customers']`.
     *
     * @param  array<int, array{0: string|null, 1: string|null}>  $identities  phone, e-mail
     * @param  array<string, mixed>  $run
     */
    public static function loadCustomers(User $actor, array $identities, array &$run): void
    {
        $phones = [];
        $emails = [];

        foreach ($identities as [$phone, $email]) {
            foreach (self::phoneKeys([$phone]) as $key) {
                $phones[substr($key, 2)] = true;
            }

            if ($email) {
                $emails[$email] = true;
            }
        }

        $run['index']['customers'] ??= [];

        if ($phones === [] && $emails === []) {
            return;
        }

        $found = collect();

        foreach (array_chunk(array_keys($phones), 500) as $chunk) {
            $found = $found->merge(Customer::query()->where('tenant_id', $actor->tenant_id)->whereIn('phone', $chunk)->get());
        }

        foreach (array_chunk(array_keys($emails), 500) as $chunk) {
            $found = $found->merge(Customer::query()->where('tenant_id', $actor->tenant_id)->whereIn('email', $chunk)->get());
        }

        $found = $found->unique('id');
        $visible = array_flip(Customer::query()->whereIn('customers.id', $found->pluck('id'))->visibleTo($actor)->pluck('customers.id')->all());

        foreach ($found as $customer) {
            self::indexAdd($run, 'customers', self::customerKeys($customer->phone, $customer->email), [
                'model' => $customer,
                'visible' => isset($visible[$customer->id]),
                'line' => null,
            ]);
        }
    }

    /** @return list<string> */
    public static function customerKeys(?string $phone, ?string $email): array
    {
        return [...self::phoneKeys([$phone]), ...($email ? ['e:'.mb_strtolower($email)] : [])];
    }

    protected function decide(User $actor, array $draft, string $onMatch, array $run): array
    {
        $plan = ['changes' => [], 'notes' => [], 'match' => null];
        $found = self::indexFind($run, 'customers', $this->claims($draft)['customers']);

        if ($found && $found['model'] === null) {
            return ['status' => 'duplicate', 'duplicate_of' => $found['line'], 'notes' => [__('crm.import.repeated', ['row' => $found['line']])]] + $plan;
        }

        // Somebody else's customer: not filled in, not overwritten, and not
        // named. A second record for the same person would only be found as a
        // duplicate later, so the row is left out and says why.
        if ($found && ! $found['visible']) {
            return ['status' => 'skip', 'notes' => [__('crm.import.matched_no_access')]] + $plan;
        }

        if (! $found) {
            if ($draft['tags'] !== null) {
                $plan['notes'][] = __('crm.import.tags_need_contact');
            }

            return ['status' => 'create'] + $plan;
        }

        /** @var Customer $existing */
        $existing = $found['model'];
        $plan['match'] = ['id' => $existing->id, 'name' => $existing->name];

        if ($onMatch === 'skip') {
            return ['status' => 'unchanged', 'notes' => [__('crm.import.matched_skipped', ['name' => $existing->name])]] + $plan;
        }

        $fields = $draft['fields'];
        $changes = $onMatch === 'overwrite'
            ? array_filter($fields, fn ($value, $key) => (string) $existing->getAttribute($key) !== (string) $value, ARRAY_FILTER_USE_BOTH)
            : array_filter($fields, fn ($value, $key) => blank($existing->getAttribute($key)), ARRAY_FILTER_USE_BOTH);

        // Matched on phone/e-mail: never rename someone to a typo of themselves
        // unless the person chose to overwrite.
        if ($onMatch !== 'overwrite') {
            unset($changes['name']);
        }

        $customChanges = $onMatch === 'overwrite'
            ? array_filter($draft['custom'], fn ($value, $key) => ($existing->custom_fields[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)
            : array_filter($draft['custom'], fn ($value, $key) => blank($existing->custom_fields[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        $tags = $draft['tags'] !== null ? $this->tagsToAdd($existing, $draft['tags'], $run, $plan['notes']) : [];
        $placed = $run['connection'] && $this->wouldPlace($actor, $existing, $run['connection']->id, $onMatch === 'overwrite');

        $plan['update'] = $changes;
        $plan['update_custom'] = $customChanges;
        $plan['tags'] = $tags;
        $plan['changes'] = [
            ...array_map(fn ($key) => $key === 'owner_user_id' ? 'owner' : $key, array_keys($changes)),
            ...array_map(fn ($key) => 'custom.'.$key, array_keys($customChanges)),
            ...($tags !== [] ? ['tags'] : []),
            ...($placed ? ['connection'] : []),
        ];

        return ['status' => $plan['changes'] !== [] ? 'update' : 'unchanged'] + $plan;
    }

    protected function write(User $actor, array $draft, array $plan, string $onMatch, array &$run): string
    {
        if ($plan['status'] === 'create') {
            $customer = $this->customers->create($actor, [
                ...$draft['fields'],
                'source' => $draft['fields']['source'] ?? 'import',
                'custom_fields' => $draft['custom'],
            ], $run['connection']);
            $this->markImported($customer, $run);

            self::indexAdd($run, 'customers', $this->claims($draft)['customers'], ['model' => $customer, 'visible' => true, 'line' => null]);

            return 'created';
        }

        /** @var Customer $existing */
        $existing = Customer::query()->findOrFail($plan['match']['id']);
        $changes = $plan['update'] ?? [];

        if (($plan['update_custom'] ?? []) !== []) {
            $changes['custom_fields'] = $plan['update_custom'];
        }

        if ($changes !== []) {
            $this->customers->update($existing, $actor, $changes);
        }

        $tagged = false;

        if (($plan['tags'] ?? []) !== []) {
            $current = $this->currentTags($existing);
            $this->customers->syncTags($existing, $actor, array_values(array_unique([...$current, ...$plan['tags']])));
            $tagged = true;
        }

        $placed = $run['connection']
            && $this->customers->placeOnConnection($existing, $actor, $run['connection'], replace: $onMatch === 'overwrite');

        return $changes !== [] || $tagged || $placed ? 'updated' : 'unchanged';
    }

    /**
     * The tags of a cell this customer does not have yet.
     *
     * @param  list<string>  $notes
     * @return list<int>
     */
    private function tagsToAdd(Customer $customer, string $value, array $run, array &$notes): array
    {
        if (! $customer->contacts()->exists()) {
            $notes[] = __('crm.import.tags_need_contact');

            return [];
        }

        $ids = [];

        foreach (array_filter(array_map('trim', preg_split('/[,;|]/', $value) ?: [])) as $name) {
            $tag = $run['tags'][mb_strtolower($name)] ?? null;

            if ($tag) {
                $ids[] = $tag->id;
            } else {
                $notes[] = __('crm.import.unknown_tag', ['value' => $name]);
            }
        }

        return array_values(array_diff(array_unique($ids), $this->currentTags($customer)));
    }

    /** @return list<int> */
    private function currentTags(Customer $customer): array
    {
        return DB::table('contact_tags')->join('contacts', 'contacts.id', '=', 'contact_tags.contact_id')
            ->where('contacts.customer_id', $customer->id)->distinct()->pluck('contact_tags.tag_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Whether placeOnConnection would change anything, without changing it. */
    private function wouldPlace(User $actor, Customer $customer, int $connectionId, bool $replace): bool
    {
        $onIt = DB::table('customer_connections')->where('customer_id', $customer->id)->where('connection_id', $connectionId)->exists();

        if (! $replace) {
            $placed = DB::table('customer_connections')->where('customer_id', $customer->id)->exists()
                || DB::table('contact_connections')
                    ->join('contacts', 'contacts.id', '=', 'contact_connections.contact_id')
                    ->where('contacts.customer_id', $customer->id)
                    ->exists();

            return ! $placed;
        }

        $others = DB::table('customer_connections')
            ->where('customer_id', $customer->id)
            ->where('connection_id', '!=', $connectionId)
            ->when(! $actor->canAccessAllConnections(), fn ($q) => $q->whereIn('connection_id', $actor->accessibleConnectionIds()))
            ->exists();

        return ! $onIt || $others;
    }

    private static function status(string $value): ?string
    {
        $value = Str::lower(Str::ascii(trim($value)));
        $words = [
            CustomerStatus::New->value => ['new', 'baru', 'novo', 'nova'],
            CustomerStatus::Prospect->value => ['prospect', 'prospek', 'calon', 'prospecto', 'lead'],
            CustomerStatus::Customer->value => ['customer', 'pelanggan', 'client', 'klien', 'cliente'],
            CustomerStatus::Inactive->value => ['inactive', 'tidak aktif', 'nonaktif', 'non aktif', 'inativo', 'inativa'],
        ];

        foreach ($words as $status => $list) {
            if (in_array($value, $list, true)) {
                return $status;
            }
        }

        return null;
    }
}
