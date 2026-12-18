<?php

namespace App\Services\Crm;

use Illuminate\Support\Facades\DB;

/**
 * The column choices a workspace made in earlier imports (crm_import_columns).
 *
 * Kept by the column's name rather than by file: a workspace's spreadsheets
 * come from the same few places and keep their headers, but not always the
 * same set or order of columns, so "Tam. calçado goes to Shoe size" carries
 * over to any file that has that column. A choice is only written by an import
 * that ran, never by a preview or a review. Customers and leads remember
 * separately: "Nome" is a customer's name in one and a business in the other.
 *
 * One row per field, not per column (Dec 2026): a column can feed several
 * fields ("Telefone" → phone and the custom field "Telefone fixo"). With one
 * row per column the field written last won — always the secondary one — and
 * the next file arrived with its name or phone column sent elsewhere.
 *
 * Memory is a suggestion, never a rule: SpreadsheetImport::guessMapping()
 * passes over a remembered field the column's values no longer fit, and the
 * dashboard can map a file from its column names alone.
 */
final class ImportMemory
{
    /** Stored for a column that was deliberately left out. */
    public const IGNORED = '';

    /**
     * What was done before with each of these columns, by index. Columns never
     * seen before are absent; a column left out is `[IGNORED]`.
     *
     * @param  list<string>  $headers
     * @return array<int, list<string>> index => fields
     */
    public static function recall(int $tenantId, string $entity, array $headers): array
    {
        $byHeader = [];

        foreach ($headers as $index => $header) {
            $key = SpreadsheetImport::headerKey($header);

            if ($key !== '') {
                $byHeader[$key][] = $index;
            }
        }

        if ($byHeader === []) {
            return [];
        }

        $remembered = DB::table('crm_import_columns')
            ->where('tenant_id', $tenantId)
            ->where('entity', $entity)
            ->whereIn('header', array_keys($byHeader))
            ->orderBy('id')
            ->get(['header', 'field']);

        $result = [];

        foreach ($remembered as $row) {
            // Two columns with the same name: only the first is taken.
            $result[$byHeader[$row->header][0]][] = (string) $row->field;
        }

        // A column left out has nothing else remembered with it.
        return array_map(
            fn (array $fields) => in_array(self::IGNORED, $fields, true) && count($fields) > 1
                ? array_values(array_diff($fields, [self::IGNORED]))
                : $fields,
            $result,
        );
    }

    /**
     * Write down what this import did. A column mapped to fields remembers all
     * of them, one deliberately left out remembers that, and one that was
     * remembered but this time had no choice made forgets it — the person
     * took it away from where it used to go.
     *
     * @param  list<string>  $headers
     * @param  array<string, int|null>  $mapping  field => column index
     * @param  list<int>  $ignored  column indexes left out on purpose
     * @param  list<string>  $fields  the fields a column may be remembered for
     */
    public static function remember(int $tenantId, string $entity, array $headers, array $mapping, array $ignored, array $fields): void
    {
        $choices = [];

        foreach ($mapping as $field => $index) {
            if ($index !== null && in_array($field, $fields, true) && isset($headers[$index])) {
                $choices[(int) $index][] = $field;
            }
        }

        foreach ($ignored as $index) {
            if (isset($headers[$index]) && ! isset($choices[$index])) {
                $choices[$index] = [self::IGNORED];
            }
        }

        $now = now();
        $write = [];
        $seen = [];

        foreach ($headers as $index => $header) {
            $key = mb_substr(SpreadsheetImport::headerKey($header), 0, 191);

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            foreach ($choices[$index] ?? [] as $field) {
                $write[] = ['tenant_id' => $tenantId, 'entity' => $entity, 'header' => $key, 'field' => $field, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        // Every column of this file is replaced as a whole: what it fed before
        // and does not feed now is forgotten, along with columns left blank.
        DB::transaction(function () use ($tenantId, $entity, $seen, $write) {
            foreach (array_chunk(array_keys($seen), 500) as $chunk) {
                DB::table('crm_import_columns')->where('tenant_id', $tenantId)->where('entity', $entity)->whereIn('header', $chunk)->delete();
            }

            foreach (array_chunk($write, 500) as $chunk) {
                DB::table('crm_import_columns')->insert($chunk);
            }
        });
    }
}
