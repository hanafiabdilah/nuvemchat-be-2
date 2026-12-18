<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomFieldType;
use App\Models\Connection;
use App\Models\CrmCustomField;
use App\Models\CrmImportBatch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Catalog\SpreadsheetReader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A spreadsheet brought into the CRM, in three steps nobody can skip:
 *
 *  1. `preview` reads the file and guesses each column from the header words
 *     people use ("Nama", "No HP", "Empresa"…). A column nobody recognises is
 *     described (a few values, the kind of field it looks like) so the
 *     dashboard can ask what to do with it, and what was chosen is remembered
 *     for the next file with that column (ImportMemory).
 *  2. `review` works out, for every row, what importing it would do — create,
 *     update whom, change nothing, or not import it and why — without writing
 *     anything. Rows the person corrects on that screen are sent back as
 *     `edits` and checked again.
 *  3. `commit` writes the rows the person kept, each decided again against the
 *     database as it is then, with the same rules the review used.
 *
 * Review and commit share one path (prepare → decide → write) so the screen
 * cannot promise what the import then does differently. Existing records are
 * looked up once per run in an index keyed by phone, e-mail and whatever else
 * identifies a record of this kind; a row the review would create claims its
 * keys, so a later row with the same phone shows up as a repeat of it.
 *
 * Subclasses say what a row becomes (CustomerImport, LeadImport).
 */
abstract class SpreadsheetImport
{
    public const MAX_ROWS = 2000;

    public const ON_MATCH = ['fill', 'overwrite', 'skip'];

    /** How a row may come out of the review. */
    public const STATUSES = ['create', 'update', 'unchanged', 'duplicate', 'skip', 'error'];

    /** How long a read file waits for its review and import. */
    private const CACHE_MINUTES = 60;

    /** The custom fields of this entity: `customer` or `lead`. */
    abstract public function entity(): string;

    /**
     * The fields a column can go to, before the custom ones.
     *
     * @return list<string>
     */
    abstract public function fields(): array;

    /** The field without which a row is not imported. */
    abstract protected function requiredField(): string;

    /**
     * Header words per field, accent-free and lowercase. Fields are tried in
     * this order, each taking the first column that names it.
     *
     * @return array<string, list<string>>
     */
    abstract protected function headerWords(): array;

    /**
     * Fields that hold a name: a column of phone numbers is never guessed as one.
     *
     * @return list<string>
     */
    protected function nameFields(): array
    {
        return [$this->requiredField()];
    }

    /**
     * What the whole run needs once: owners, lookups, options.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    abstract protected function begin(User $actor, array $options): array;

    /**
     * One row read into what would be written, before anything is looked up.
     * Returns `error` when the row cannot be imported at all.
     *
     * @param  array<string, string|null>  $row
     * @param  array<string, mixed>  $run
     * @return array{error?: string, name: string|null, notes: list<string>, values: array<string, mixed>}&array<string, mixed>
     */
    abstract protected function prepare(User $actor, array $row, array $run): array;

    /**
     * Load the existing records the prepared rows could be, into `$run['index']`.
     *
     * @param  array<int, array<string, mixed>>  $drafts
     * @param  array<string, mixed>  $run
     */
    abstract protected function load(User $actor, array $drafts, array &$run): void;

    /**
     * What importing this row would do. Returns at least `status` (create,
     * update, unchanged, duplicate, skip), `notes`, `changes` and `match`.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    abstract protected function decide(User $actor, array $draft, string $onMatch, array $run): array;

    /**
     * Carry out a decision. Returns created, updated or unchanged.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $run
     */
    abstract protected function write(User $actor, array $draft, array $plan, string $onMatch, array &$run): string;

    /**
     * What the review says once, above the rows — about the file, not a row.
     *
     * @param  array<int, array<string, mixed>>  $drafts
     * @param  array<string, mixed>  $run
     * @return list<string>
     */
    protected function notices(array $drafts, array $run): array
    {
        return [];
    }

    /**
     * Mark a record this import created with its batch, so undoing the import
     * finds it. Quietly: it was saved a moment ago, and observers have nothing
     * to learn from the column.
     *
     * @param  array<string, mixed>  $run
     */
    protected function markImported(Model $record, array $run): void
    {
        if (isset($run['batch_id'])) {
            $record->forceFill(['import_batch_id' => $run['batch_id']])->saveQuietly();
        }
    }

    /**
     * The keys a row would claim in the index if it were created.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, list<string>>  index name => keys
     */
    abstract protected function claims(array $draft): array;

    /**
     * @return array{token: string, format: string, ignored: int, headers: list<string>, mapping: array<string, int|null>, remembered: list<string>, ignored_columns: list<int>, columns: list<array{type: string, options: list<string>, samples: list<string>}>, custom_fields: list<array{key: string, label: string, type: string}>, mismatched: list<array{field: string, column: int}>, guessed: array<string, int|null>, rows: list<list<string>>, total_rows: int, area_code: array{suggested: string|null, missing: array<int, int>}|null}
     */
    public function preview(int $tenantId, UploadedFile $file): array
    {
        // An address book (a phone's or Google Contacts' export) becomes the
        // same table a spreadsheet does; from here on nothing tells them apart.
        $book = ContactBook::looksLikeVcard((string) file_get_contents($file->getRealPath(), length: 512))
            ? ContactBook::fromVcard((string) file_get_contents($file->getRealPath()))
            : null;

        if ($book === null) {
            $rows = SpreadsheetReader::read($file->getRealPath(), $file->getClientOriginalExtension());
            $book = ContactBook::fromExportRows($rows);
        }

        if ($book !== null) {
            $rows = $book->table();
        }

        // Rows with nothing in them are what spreadsheets leave below the data.
        $rows = array_values(array_filter($rows, fn ($row) => collect($row)->contains(fn ($cell) => trim((string) $cell) !== '')));

        if (count($rows) < 2) {
            throw ValidationException::withMessages(['file' => __($this->message('empty'))]);
        }

        if (count($rows) > self::MAX_ROWS + 1) {
            throw ValidationException::withMessages(['file' => __($this->message('too_many'), ['max' => self::MAX_ROWS])]);
        }

        $headers = array_map(fn ($cell) => trim((string) $cell), array_shift($rows));
        $rows = array_map(fn ($row) => array_map(fn ($cell) => (string) $cell, $row), $rows);
        $definitions = $this->definitions($tenantId);
        $remembered = ImportMemory::recall($tenantId, $this->entity(), $headers);
        $columns = self::describeColumns($headers, $rows);
        $customFields = $definitions->map(fn ($d) => ['key' => $d->key, 'label' => $d->label, 'type' => $d->type->value])->values()->all();
        $mapping = $this->guessMapping($headers, $customFields, $remembered, $columns);
        $types = collect($customFields)->mapWithKeys(fn ($f) => ['custom.'.$f['key'] => $f['type']])->all();
        $token = (string) Str::uuid();

        Cache::put($this->cacheKey($tenantId, $token), [
            'rows' => $rows,
            'headers' => $headers,
            // Shown in the import history, so a wrong import can be found again.
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255) ?: null,
        ], now()->addMinutes(self::CACHE_MINUTES));

        return [
            'token' => $token,
            // "spreadsheet", or the address book it was read from.
            'format' => $book?->format ?? 'spreadsheet',
            'ignored' => $book?->ignored ?? 0,
            'headers' => $headers,
            'mapping' => $mapping,
            // Fields mapped as an earlier import did, rather than guessed.
            'remembered' => array_values(array_filter(
                array_keys($mapping),
                fn ($field) => $mapping[$field] !== null && in_array($field, $remembered[$mapping[$field]] ?? [], true),
            )),
            // Choices an earlier import made that this file's values no longer
            // fit ("Telefone" remembered as the phone, but holding names).
            'mismatched' => $this->mismatched($remembered, $mapping, $columns, $types),
            // Columns an earlier import left out on purpose.
            'ignored_columns' => array_keys(array_filter($remembered, fn ($fields) => $fields === [ImportMemory::IGNORED])),
            // The same file mapped from its column names and values alone, for
            // "Ignore what was remembered".
            'guessed' => $remembered === [] ? $mapping : $this->guessMapping($headers, $customFields, [], $columns),
            'columns' => $columns,
            'custom_fields' => $customFields,
            'rows' => array_slice($rows, 0, 10),
            'total_rows' => count($rows),
            'area_code' => self::areaCodeHint($rows, Tenant::find($tenantId)?->market?->phone_country),
        ];
    }

    /**
     * What importing would do to every row, written nowhere.
     *
     * @param  array<string, int|null>  $mapping  field (or "custom.{key}") => column index
     * @param  array<string, mixed>  $options  area_code, connection, edits, group_id…
     * @param  list<int>|null  $only  the rows to report; all of them when null
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>, notices: list<string>}
     */
    public function review(User $actor, string $token, array $mapping, string $onMatch, array $options = [], ?array $only = null): array
    {
        $cached = $this->cached($actor, $token);
        $this->assertChoices($mapping, $onMatch);

        $run = $this->begin($actor, $options) + ['definitions' => $this->definitions($actor->tenant_id)->keyBy('key'), 'index' => []];
        $edits = $options['edits'] ?? [];
        $drafts = [];

        foreach ($cached['rows'] as $index => $raw) {
            $drafts[$index] = $this->draft($actor, $raw, $mapping, $edits[$index] ?? [], $run);
        }

        $this->load($actor, array_filter($drafts, fn ($draft) => ! isset($draft['error'])), $run);

        $totals = array_fill_keys(self::STATUSES, 0);
        $report = $only === null ? null : array_flip($only);
        $rows = [];

        foreach ($drafts as $index => $draft) {
            $line = $index + 2;
            $plan = isset($draft['error'])
                ? ['status' => 'error', 'notes' => [$draft['error']], 'changes' => [], 'match' => null]
                : $this->decide($actor, $draft, $onMatch, $run);

            // A row that would be created claims its phone, e-mail… so a later
            // row with the same ones is shown as a repeat of it.
            if ($plan['status'] === 'create') {
                foreach ($this->claims($draft) as $name => $keys) {
                    self::indexAdd($run, $name, $keys, ['model' => null, 'visible' => true, 'line' => $line]);
                }
            }

            $totals[$plan['status']]++;

            if ($report !== null && ! isset($report[$index])) {
                continue;
            }

            $rows[] = [
                'index' => $index,
                'line' => $line,
                'name' => $draft['name'] ?? null,
                'status' => $plan['status'],
                'duplicate_of' => $plan['duplicate_of'] ?? null,
                'match' => $plan['match'] ?? null,
                'changes' => array_values($plan['changes'] ?? []),
                'cells' => $draft['cells'],
                'values' => (object) ($draft['values'] ?? []),
                'notes' => array_values(array_unique([...($draft['notes'] ?? []), ...($plan['notes'] ?? [])])),
                'edited' => array_keys($edits[$index] ?? []),
            ];
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
            'notices' => $this->notices(array_filter($drafts, fn ($draft) => ! isset($draft['error'])), $run),
        ];
    }

    /**
     * Import the rows the person kept.
     *
     * @param  array<string, int|null>  $mapping  field (or "custom.{key}") => column index
     * @param  array<string, mixed>  $options  area_code, connection, ignored_columns, edits, skip_rows, group_id…
     * @return array{created: int, updated: int, unchanged: int, skipped: int, batch_id: int|null, rows: list<array{row: int, name: string|null, status: string, message: string|null}>}
     */
    public function commit(User $actor, string $token, array $mapping, string $onMatch, array $options = []): array
    {
        $cached = $this->cached($actor, $token);
        $this->assertChoices($mapping, $onMatch);

        $run = $this->begin($actor, $options) + ['definitions' => $this->definitions($actor->tenant_id)->keyBy('key'), 'index' => []];
        $edits = $options['edits'] ?? [];
        $left = array_flip(array_map('intval', $options['skip_rows'] ?? []));
        $drafts = [];

        foreach ($cached['rows'] as $index => $raw) {
            if (! isset($left[$index])) {
                $drafts[$index] = $this->draft($actor, $raw, $mapping, $edits[$index] ?? [], $run);
            }
        }

        $this->load($actor, array_filter($drafts, fn ($draft) => ! isset($draft['error'])), $run);

        // The batch exists before the first row is written, so every record
        // this import creates can carry it — that is what an undo reads.
        $batch = CrmImportBatch::create([
            'tenant_id' => $actor->tenant_id,
            'user_id' => $actor->id,
            'kind' => $this->entity().'s',
            'file_name' => $cached['file_name'] ?? null,
        ]);
        $run['batch_id'] = $batch->id;

        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'rows' => []];
        $note = function (int $line, ?string $name, string $status, array $notes) use (&$report) {
            if ($notes !== [] && count($report['rows']) < 200) {
                $report['rows'][] = ['row' => $line, 'name' => $name, 'status' => $status, 'message' => implode(' ', array_unique($notes))];
            }
        };

        try {
            CrmNotifier::batch(function () use ($actor, $drafts, $onMatch, &$run, &$report, $note) {
                foreach ($drafts as $index => $draft) {
                    $line = $index + 2;
                    $name = $draft['name'] ?? null;

                    if (isset($draft['error'])) {
                        $report['skipped']++;
                        $note($line, $name, 'skipped', [$draft['error']]);

                        continue;
                    }

                    try {
                        $plan = $this->decide($actor, $draft, $onMatch, $run);

                        if (in_array($plan['status'], ['skip', 'duplicate'], true)) {
                            $report['skipped']++;
                            $note($line, $name, 'skipped', [...$draft['notes'], ...$plan['notes']]);

                            continue;
                        }

                        // What the review called "no change" is not written at all.
                        $status = $plan['status'] === 'unchanged' ? 'unchanged' : $this->write($actor, $draft, $plan, $onMatch, $run);
                        $report[$status]++;
                        $note($line, $name, $status, [...$draft['notes'], ...$plan['notes']]);
                    } catch (ValidationException $e) {
                        $report['skipped']++;
                        $note($line, $name, 'skipped', [(string) collect($e->errors())->flatten()->first()]);
                    }
                }
            });
        } finally {
            // Counted even when a row failed halfway: what was created is real.
            // A run that changed nothing is not history anybody needs.
            // (A row that threw after its record was saved still carries the
            // batch, so the batch stays for the undo to find it.)
            if ($report['created'] + $report['updated'] === 0
                && ! $batch->customers()->exists() && ! $batch->leads()->exists()) {
                $batch->delete();
            } else {
                $batch->update([
                    'created_count' => $report['created'],
                    'updated_count' => $report['updated'],
                    'skipped_count' => $report['skipped'],
                ]);
            }
        }

        $report['batch_id'] = $batch->exists ? $batch->id : null;

        Cache::forget($this->cacheKey($actor->tenant_id, $token));

        // A preview cached before this was deployed has no headers to remember by.
        if (isset($cached['headers'])) {
            ImportMemory::remember(
                $actor->tenant_id,
                $this->entity(),
                $cached['headers'],
                $mapping,
                array_values(array_map('intval', $options['ignored_columns'] ?? [])),
                [...$this->fields(), ...$run['definitions']->keys()->map(fn ($key) => 'custom.'.$key)->all()],
            );
        }

        return $report;
    }

    /**
     * @param  list<string>  $raw
     * @param  array<string, int|null>  $mapping
     * @param  array<string, string|null>  $edits
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function draft(User $actor, array $raw, array $mapping, array $edits, array $run): array
    {
        $row = [];

        foreach ($mapping as $field => $index) {
            if ($index === null) {
                continue;
            }

            $row[$field] = array_key_exists($field, $edits) ? (string) $edits[$field] : (string) ($raw[(int) $index] ?? '');
        }

        $draft = $this->prepare($actor, $row, $run);
        // The cells as read (and corrected), for the review table to edit.
        $draft['cells'] = (object) $row;
        $draft['notes'] ??= [];

        return $draft;
    }

    /**
     * @param  array<string, int|null>  $mapping
     */
    private function assertChoices(array $mapping, string $onMatch): void
    {
        if (($mapping[$this->requiredField()] ?? null) === null) {
            throw ValidationException::withMessages(['mapping.'.$this->requiredField() => __($this->message('name_required'))]);
        }

        if (! in_array($onMatch, self::ON_MATCH, true)) {
            throw ValidationException::withMessages(['on_match' => __('crm.import.invalid')]);
        }
    }

    /** @return array{rows: list<list<string>>, headers?: list<string>} */
    private function cached(User $actor, string $token): array
    {
        $cached = Cache::get($this->cacheKey($actor->tenant_id, $token));

        if (! is_array($cached)) {
            throw ValidationException::withMessages(['token' => __('crm.import.expired')]);
        }

        return $cached;
    }

    /** @return Collection<int, CrmCustomField> */
    protected function definitions(int $tenantId): Collection
    {
        return CustomFields::definitions($tenantId, $this->entity());
    }

    /**
     * The custom fields of a row, read the way the people who typed them meant.
     *
     * @param  array<string, string|null>  $row
     * @param  array<string, mixed>  $run
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    protected function customValues(array $row, array $run, array &$notes): array
    {
        $custom = [];

        foreach ($run['definitions'] as $key => $definition) {
            $value = $row['custom.'.$key] ?? null;

            if (filled($value)) {
                $normalized = CustomFields::normalize($definition, ImportValue::coerce($definition, (string) $value));

                if ($normalized !== null) {
                    $custom[$key] = $normalized;
                } else {
                    $notes[] = __('crm.import.invalid_field', ['field' => $definition->label]);
                }
            }
        }

        return $custom;
    }

    /** The user a cell names, by e-mail or name. */
    protected function owner(string $value, array $run): ?User
    {
        $needle = mb_strtolower(trim($value));

        return $run['users']->first(fn (User $u) => mb_strtolower((string) $u->email) === $needle || mb_strtolower($u->name) === $needle);
    }

    /** @return array<string, mixed> */
    protected function people(User $actor): array
    {
        return [
            // An owner column naming someone who left imports with no owner.
            'users' => User::query()->active()->where('tenant_id', $actor->tenant_id)->get(['id', 'name', 'email']),
            'calling_code' => $actor->tenant?->market?->phone_country,
        ];
    }

    /**
     * A phone as the import keeps it, or null with a note on the row. A
     * Brazilian number saved without its area code gets the one chosen in the
     * preview; with none chosen it is left out, never stored as a number that
     * belongs to somebody else.
     *
     * @param  list<string>  $notes
     */
    protected function phone(string $value, array $run, array &$notes): ?string
    {
        $phone = ImportPhone::prepare($value, $run['calling_code'], $run['area_code']);

        if ($phone === null) {
            $notes[] = __('crm.import.no_area_code', ['value' => $value]);

            return null;
        }

        try {
            return app(CustomerService::class)->validate($run['tenant_id'], ['phone' => $phone], creating: false)['phone'] ?? null;
        } catch (ValidationException $e) {
            $notes[] = (string) collect($e->errors())->flatten()->first();

            return null;
        }
    }

    /** @param  list<string>  $notes */
    protected function email(string $value, array $run, array &$notes): ?string
    {
        try {
            return app(CustomerService::class)->validate($run['tenant_id'], ['email' => trim($value)], creating: false)['email'] ?? null;
        } catch (ValidationException $e) {
            $notes[] = (string) collect($e->errors())->flatten()->first();

            return null;
        }
    }

    /**
     * Put an entry in an index under every key.
     *
     * @param  array<string, mixed>  $run
     * @param  list<string>  $keys
     * @param  array{model: mixed, visible: bool, line: int|null}  $entry
     */
    protected static function indexAdd(array &$run, string $name, array $keys, array $entry): void
    {
        foreach (array_unique($keys) as $key) {
            $run['index'][$name][$key][] = $entry;
        }
    }

    /**
     * The record these keys belong to: one the importer sees first, else any.
     * A record created earlier in this run counts; in a review, a row that
     * would be created does too (`model` null, `line` its row).
     *
     * @param  array<string, mixed>  $run
     * @param  list<string>  $keys
     * @return array{model: mixed, visible: bool, line: int|null}|null
     */
    protected static function indexFind(array $run, string $name, array $keys): ?array
    {
        $found = [];

        foreach ($keys as $key) {
            foreach ($run['index'][$name][$key] ?? [] as $entry) {
                $found[] = $entry;
            }
        }

        if ($found === []) {
            return null;
        }

        // Existing records before rows of this file, then the oldest.
        usort($found, fn ($a, $b) => [$a['model'] === null, $a['model']?->id ?? $a['line']] <=> [$b['model'] === null, $b['model']?->id ?? $b['line']]);

        foreach ($found as $entry) {
            if ($entry['visible']) {
                return $entry;
            }
        }

        return $found[0];
    }

    /**
     * @param  list<string|null>  $phones
     * @return list<string>
     */
    protected static function phoneKeys(array $phones): array
    {
        $keys = [];

        foreach (array_filter($phones) as $phone) {
            foreach (\App\Support\PhoneVariants::of($phone) as $variant) {
                $keys[] = 'p:'.$variant;
            }
        }

        return $keys;
    }

    /**
     * For a Brazilian workspace: how many numbers in each column were saved
     * without an area code, and the area code most of the others have — the
     * owner's own, nearly always, since a local number is one saved in the
     * owner's city. Per column because the person may map the phone to another
     * column than the one guessed. Null when no column has such a number.
     *
     * @param  list<list<string>>  $rows
     * @return array{suggested: string|null, missing: array<int, int>}|null
     */
    private static function areaCodeHint(array $rows, ?string $callingCode): ?array
    {
        $missing = [];
        $seen = [];

        foreach ($rows as $row) {
            foreach ($row as $index => $value) {
                $value = trim((string) $value);

                // Only what could be a phone: no letters, and not a date
                // (1990-05-12 has the eight digits of a local number).
                if ($value === '' || preg_match('/[^\d\s()+\-.]/', $value) || preg_match('/^\d{4}-\d{2}-\d{2}$|^\d{1,2}[.\-]\d{1,2}[.\-]\d{2,4}$/', $value)) {
                    continue;
                }

                if (ImportPhone::lacksAreaCode($value, $callingCode)) {
                    $missing[$index] = ($missing[$index] ?? 0) + 1;
                } elseif ($area = ImportPhone::areaCode($value, $callingCode)) {
                    $seen[$index][$area] = ($seen[$index][$area] ?? 0) + 1;
                }
            }
        }

        if ($missing === []) {
            return null;
        }

        // The suggestion comes from the columns that also hold the numbers
        // with no area code, never from a column of something else.
        $counts = [];
        foreach (array_keys($missing) as $index) {
            foreach ($seen[$index] ?? [] as $area => $count) {
                $counts[$area] = ($counts[$area] ?? 0) + $count;
            }
        }

        arsort($counts);

        return ['suggested' => $counts === [] ? null : (string) array_key_first($counts), 'missing' => $missing];
    }

    /**
     * A header the way columns are compared and remembered: no accents, no
     * case, punctuation as spaces.
     */
    public static function headerKey(string $header): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', Str::lower(Str::ascii($header)))));
    }

    /**
     * For each column: a few of its values, and the kind of custom field it
     * looks like — what the dashboard shows when it asks what a column is.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @return list<array{type: string, options: list<string>, samples: list<string>, phones: bool, emails: bool}>
     */
    private static function describeColumns(array $headers, array $rows): array
    {
        $columns = [];

        foreach (array_keys($headers) as $index) {
            $values = array_values(array_filter(array_map(fn ($row) => trim((string) ($row[$index] ?? '')), $rows), fn ($value) => $value !== ''));
            $guess = ImportValue::guess($values);
            $phones = count(array_filter($values, fn ($value) => preg_match('/^[\d\s()+\-.]{8,}$/', $value) === 1));
            $emails = count(array_filter($values, fn ($value) => str_contains($value, '@')));

            $columns[] = $guess + [
                'samples' => array_values(array_slice(array_unique($values), 0, 3)),
                // Mostly numbers of eight digits or more: not a name.
                'phones' => $values !== [] && $phones / count($values) >= 0.8,
                // Mostly addresses with an @: not a name, not a phone.
                'emails' => $values !== [] && $emails / count($values) >= 0.8,
            ];
        }

        return $columns;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array{key: string, label: string, type?: string}>  $customFields
     * @param  array<int, list<string>>  $remembered  index => fields (or [ImportMemory::IGNORED]), from earlier imports
     * @param  list<array{phones?: bool, emails?: bool, samples?: list<string>}>  $columns  what the columns hold, when known
     * @return array<string, int|null>
     */
    public function guessMapping(array $headers, array $customFields = [], array $remembered = [], array $columns = []): array
    {
        $normalize = fn ($text) => self::headerKey((string) $text);
        $normalized = array_map($normalize, $headers);
        $mapping = array_fill_keys($this->fields(), null);
        $taken = [];

        $types = [];

        foreach ($customFields as $field) {
            $mapping['custom.'.$field['key']] = null;
            $types['custom.'.$field['key']] = $field['type'] ?? null;
        }

        // What the workspace did with these columns before comes first —
        // including leaving one out, which is not then guessed again. A choice
        // naming a field that no longer exists, or one this column's values no
        // longer fit, is passed over; a column whose every remembered field was
        // passed over is guessed like a new one.
        foreach ($remembered as $index => $fields) {
            if (! isset($headers[$index])) {
                continue;
            }

            if ($fields === [ImportMemory::IGNORED]) {
                $taken[$index] = true;

                continue;
            }

            foreach ($fields as $field) {
                if (array_key_exists($field, $mapping) && $mapping[$field] === null
                    && $this->fits($field, $columns[$index] ?? [], $types[$field] ?? null)) {
                    $mapping[$field] = $index;
                    $taken[$index] = true;
                }
            }
        }

        // Custom fields next, by their exact label or key: a column named
        // after the workspace's own field is that field, not a guess.
        foreach ($customFields as $field) {
            if ($mapping['custom.'.$field['key']] !== null) {
                continue;
            }

            foreach ($normalized as $index => $header) {
                if (! isset($taken[$index]) && $header !== '' && in_array($header, [$normalize($field['label']), $normalize($field['key'])], true)) {
                    $mapping['custom.'.$field['key']] = $index;
                    $taken[$index] = true;
                    break;
                }
            }
        }

        foreach ($this->headerWords() as $field => $words) {
            if ($mapping[$field] !== null) {
                continue;
            }

            foreach ($normalized as $index => $header) {
                if (isset($taken[$index]) || $header === '') {
                    continue;
                }

                // "Contato" over a column of numbers is the phone, not a person.
                if (in_array($field, $this->nameFields(), true) && ($columns[$index]['phones'] ?? false)) {
                    continue;
                }

                if (array_intersect($words, explode(' ', $header)) !== [] || in_array($header, $words, true)) {
                    $mapping[$field] = $index;
                    $taken[$index] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Whether a column's values can be a field at all. Memory and header words
     * are both about names; this is about what the column holds. A column with
     * nothing in it fits anything — there is nothing to tell.
     *
     * @param  array{phones?: bool, emails?: bool, samples?: list<string>}  $column
     */
    public function fits(string $field, array $column, ?string $customType = null): bool
    {
        if (($column['samples'] ?? []) === []) {
            return true;
        }

        $phones = $column['phones'] ?? false;
        $emails = $column['emails'] ?? false;

        if ($field === 'phone' || $customType === CustomFieldType::Phone->value) {
            return $phones;
        }

        if ($field === 'email' || $customType === CustomFieldType::Email->value) {
            return $emails;
        }

        // Names and labels: a column of phone numbers or addresses is not one.
        // Custom text fields are not checked — "Telefone fixo" is a text field
        // full of numbers, on purpose.
        if (in_array($field, [...$this->nameFields(), 'owner', 'job_title', 'status', 'source', 'tags', 'group', 'industry'], true)) {
            return ! $phones && ! $emails;
        }

        return true;
    }

    /**
     * Remembered choices this file's values no longer fit.
     *
     * @param  array<int, list<string>>  $remembered
     * @param  array<string, int|null>  $mapping
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, string>  $types
     * @return list<array{field: string, column: int}>
     */
    private function mismatched(array $remembered, array $mapping, array $columns, array $types): array
    {
        $result = [];

        foreach ($remembered as $index => $fields) {
            foreach ($fields as $field) {
                if ($field !== ImportMemory::IGNORED && array_key_exists($field, $mapping) && $mapping[$field] !== $index
                    && ! $this->fits($field, $columns[$index] ?? [], $types[$field] ?? null)) {
                    $result[] = ['field' => $field, 'column' => $index];
                }
            }
        }

        return $result;
    }

    /** A message that names the kind of record: "customer" or "lead". */
    private function message(string $key): string
    {
        return $this->entity() === 'customer' ? "crm.import.{$key}" : "crm.import.{$this->entity()}_{$key}";
    }

    private function cacheKey(int $tenantId, string $token): string
    {
        return "crm:{$this->entity()}-import:{$tenantId}:{$token}";
    }

    /** @return array<string, mixed> the options every run shares */
    protected function common(User $actor, array $options): array
    {
        return [
            'tenant_id' => $actor->tenant_id,
            'area_code' => ImportPhone::valid($options['area_code'] ?? null),
            'connection' => ($options['connection'] ?? null) instanceof Connection ? $options['connection'] : null,
        ] + $this->people($actor);
    }
}
