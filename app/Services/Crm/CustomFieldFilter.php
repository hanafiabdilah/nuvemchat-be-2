<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomFieldType;
use App\Models\CrmCustomField;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * A list page's filters on the workspace's own CRM fields — "Cidade contém
 * Passo Fundo", "Verba a partir de 5000", "MEI: sim".
 *
 * Each condition travels as one string, `key:operator[:value]`, so it fits a
 * query string and a saved view (which keeps only scalars and lists of
 * scalars) as it is. Conditions combine with AND. A key the workspace does
 * not have, an operator that does not fit the field or a value of the wrong
 * shape is refused (422), not dropped: a filter silently ignored would show,
 * export or bulk-edit more records than the page says.
 *
 * Values are read with JSON_VALUE: a missing key and a JSON null both read as
 * NULL, a boolean as '1'/'0'. Text is compared without case or accents — the
 * stored JSON is utf8mb4_bin, which would make "passo fundo" miss "Passo Fundo".
 */
final class CustomFieldFilter
{
    public const MAX = 10;

    private const TEXTUAL = ['text', 'url', 'phone', 'email'];

    /** operator => the field types it applies to */
    private const OPERATORS = [
        'contains' => self::TEXTUAL,
        'equals' => [...self::TEXTUAL, 'number', 'date', 'select', 'boolean'],
        'gte' => ['number', 'date'],
        'lte' => ['number', 'date'],
        'empty' => [...self::TEXTUAL, 'number', 'date', 'select', 'boolean'],
        'filled' => [...self::TEXTUAL, 'number', 'date', 'select', 'boolean'],
    ];

    /** Validation for the list parameter that carries the conditions. */
    public static function rules(string $param = 'custom'): array
    {
        return [
            $param => ['nullable', 'array', 'max:'.self::MAX],
            $param.'.*' => ['string', 'max:300'],
        ];
    }

    /**
     * The conditions, checked against the workspace's fields of `$entity`.
     *
     * @param  list<string>  $raw  `key:operator[:value]` strings
     * @return list<array{key: string, type: CustomFieldType, operator: string, value: mixed}>
     */
    public static function parse(int $tenantId, string $entity, array $raw, string $param = 'custom'): array
    {
        if ($raw === []) {
            return [];
        }

        $definitions = CustomFields::definitions($tenantId, $entity)->keyBy('key');
        $conditions = [];

        foreach (array_values($raw) as $index => $item) {
            $parts = explode(':', (string) $item, 3);
            $definition = $definitions->get($parts[0]);
            $operator = $parts[1] ?? '';

            if (! $definition || ! in_array($definition->type->value, self::OPERATORS[$operator] ?? [], true)) {
                throw self::invalid($param, $index);
            }

            $value = null;

            if (! in_array($operator, ['empty', 'filled'], true)) {
                $value = self::value($definition, $operator, $parts[2] ?? null);

                if ($value === null) {
                    throw self::invalid($param, $index);
                }
            }

            $conditions[] = ['key' => $definition->key, 'type' => $definition->type, 'operator' => $operator, 'value' => $value];
        }

        return $conditions;
    }

    /**
     * @param  string  $column  the qualified JSON column, e.g. `customers.custom_fields`
     * @param  list<array{key: string, type: CustomFieldType, operator: string, value: mixed}>  $conditions  from parse()
     */
    public static function apply(Builder $query, string $column, array $conditions): Builder
    {
        foreach ($conditions as $condition) {
            // The key is one of the workspace's own (parse() checked it); it is
            // still bound, never interpolated.
            $path = '$."'.$condition['key'].'"';
            $read = "JSON_VALUE({$column}, ?)";

            match ($condition['operator']) {
                'empty' => $query->where(fn (Builder $w) => $w->whereRaw("{$read} IS NULL", [$path])->orWhereRaw("{$read} = ''", [$path])),
                'filled' => $query->whereRaw("{$read} IS NOT NULL", [$path])->whereRaw("{$read} <> ''", [$path]),
                'contains' => $query->whereRaw("{$read} COLLATE utf8mb4_unicode_ci LIKE ?", [$path, '%'.self::escapeLike($condition['value']).'%']),
                default => self::compare($query, $read, $path, $condition),
            };
        }

        return $query;
    }

    /**
     * A lead query, narrowed by the lead's own fields and by the fields of the
     * person it is linked to — the two kinds of field columns the lead list
     * shows. Shared by the list and its export, so both mean the same leads.
     *
     * @param  list<string>  $leadRaw  `custom` conditions (lead fields)
     * @param  list<string>  $personRaw  `customer_custom` conditions (customer fields)
     */
    public static function applyToLeads(Builder $query, int $tenantId, array $leadRaw, array $personRaw, string $leadParam = 'custom', string $personParam = 'customer_custom'): Builder
    {
        $own = self::parse($tenantId, 'lead', $leadRaw, $leadParam);
        $person = self::parse($tenantId, 'customer', $personRaw, $personParam);

        if ($own !== []) {
            self::apply($query, 'crm_leads.custom_fields', $own);
        }

        if ($person !== []) {
            $query->whereHas('customer', fn (Builder $customer) => self::apply($customer, 'customers.custom_fields', $person));
        }

        return $query;
    }

    /** @param  array{key: string, type: CustomFieldType, operator: string, value: mixed}  $condition */
    private static function compare(Builder $query, string $read, string $path, array $condition): void
    {
        $sign = ['equals' => '=', 'gte' => '>=', 'lte' => '<='][$condition['operator']];

        match ($condition['type']) {
            CustomFieldType::Number => $query->whereRaw("CAST({$read} AS DECIMAL(30,6)) {$sign} ?", [$path, $condition['value']]),
            CustomFieldType::Boolean => $query->whereRaw("{$read} = ?", [$path, $condition['value'] ? '1' : '0']),
            // Y-m-d strings: comparing them as text is comparing the dates.
            CustomFieldType::Date => $query->whereRaw("{$read} {$sign} ?", [$path, $condition['value']]),
            default => $query->whereRaw("{$read} COLLATE utf8mb4_unicode_ci = ?", [$path, $condition['value']]),
        };
    }

    /** The value a condition compares with, in the shape the field stores; null when it does not fit. */
    private static function value(CrmCustomField $field, string $operator, ?string $raw): mixed
    {
        $raw = trim((string) $raw);

        if ($raw === '' || mb_strlen($raw) > 200) {
            return null;
        }

        if ($operator === 'contains') {
            // Phones are stored as digits: "(54) 9999" finds "55549999…".
            if ($field->type === CustomFieldType::Phone) {
                $digits = preg_replace('/\D/', '', $raw);

                return $digits === '' ? null : $digits;
            }

            return $raw;
        }

        // Equality on free text compares with what was typed; every other kind
        // takes the same normalisation a stored value gets.
        return $field->type === CustomFieldType::Text ? $raw : CustomFields::normalize($field, $raw);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function invalid(string $param, int $index): ValidationException
    {
        return ValidationException::withMessages(["{$param}.{$index}" => __('crm.custom_fields.invalid_filter')]);
    }
}
