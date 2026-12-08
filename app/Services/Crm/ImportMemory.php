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
 */
final class ImportMemory
{
    /** Stored for a column that was deliberately left out. */
    public const IGNORED = '';

    /**
     * What was done before with each of these columns, by index. Columns never
     * seen before are absent.
     *
     * @param  list<string>  $headers
     * @return array<int, string> index => field, or IGNORED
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
            ->pluck('field', 'header');

        $result = [];

        foreach ($remembered as $header => $field) {
            // Two columns with the same name: only the first is taken.
            $result[$byHeader[$header][0]] = (string) $field;
        }

        return $result;
    }

    /**
     * Write down what this import did. A column mapped to a field remembers
     * it, one deliberately left out remembers that, and one that was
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
                $choices[(int) $index] = $field;
            }
        }

        foreach ($ignored as $index) {
            if (isset($headers[$index]) && ! isset($choices[$index])) {
                $choices[$index] = self::IGNORED;
            }
        }

        $now = now();
        $write = [];
        $forget = [];

        foreach ($headers as $index => $header) {
            $key = SpreadsheetImport::headerKey($header);

            if ($key === '' || isset($write[$key])) {
                continue;
            }

            if (array_key_exists($index, $choices)) {
                $write[$key] = ['tenant_id' => $tenantId, 'entity' => $entity, 'header' => mb_substr($key, 0, 191), 'field' => $choices[$index], 'created_at' => $now, 'updated_at' => $now];
            } else {
                $forget[] = $key;
            }
        }

        if ($write !== []) {
            DB::table('crm_import_columns')->upsert(array_values($write), ['tenant_id', 'entity', 'header'], ['field', 'updated_at']);
        }

        if ($forget !== []) {
            DB::table('crm_import_columns')->where('tenant_id', $tenantId)->where('entity', $entity)->whereIn('header', $forget)->delete();
        }
    }
}
