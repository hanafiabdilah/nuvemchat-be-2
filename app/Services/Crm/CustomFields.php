<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomFieldType;
use App\Models\CrmCustomField;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The workspace's own fields on customers and leads: the definitions, and
 * checking a set of values against them before it is stored.
 */
class CustomFields
{
    public const MAX_FIELDS_PER_ENTITY = 50;

    public const MAX_TEXT = 1000;

    /** @return Collection<int, CrmCustomField> */
    public static function definitions(int $tenantId, string $entity): Collection
    {
        return CrmCustomField::query()
            ->where('tenant_id', $tenantId)
            ->where('entity', $entity)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * Merge `$input` into `$current`, checked against the definitions.
     *
     * A key that is not defined is refused rather than dropped — a value
     * silently thrown away reads as saved. Null (or an empty string) clears a
     * field.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function apply(int $tenantId, string $entity, array $current, array $input): array
    {
        $definitions = self::definitions($tenantId, $entity)->keyBy('key');
        $errors = [];
        $callingCode = null;

        foreach ($input as $key => $value) {
            $definition = $definitions->get($key);

            if (! $definition) {
                $errors["custom_fields.{$key}"] = __('crm.custom_fields.unknown', ['key' => $key]);

                continue;
            }

            if ($value === null || $value === '') {
                unset($current[$key]);

                continue;
            }

            // A phone typed the national way ("11 99999-0000") gets the
            // workspace's country code, the same as the customer's own phone,
            // so the number can be written to from a connection.
            if ($definition->type === CustomFieldType::Phone && is_scalar($value)) {
                $callingCode ??= Tenant::find($tenantId)?->market?->phone_country ?? '';
                $value = CustomerService::canonicalPhone((string) $value, $callingCode ?: null);
            }

            $normalized = self::normalize($definition, $value);

            if ($normalized === null) {
                $errors["custom_fields.{$key}"] = __('crm.custom_fields.invalid', ['field' => $definition->label]);

                continue;
            }

            $current[$key] = $normalized;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $current;
    }

    /** The value in its stored shape, or null when it does not fit the type. */
    public static function normalize(CrmCustomField $field, mixed $value): mixed
    {
        return match ($field->type) {
            CustomFieldType::Text => is_scalar($value) && mb_strlen((string) $value) <= self::MAX_TEXT ? trim((string) $value) : null,
            CustomFieldType::Number => is_numeric($value) ? $value + 0 : null,
            CustomFieldType::Date => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false ? $value : null,
            CustomFieldType::Boolean => is_bool($value) ? $value : (in_array($value, [0, 1, '0', '1', 'true', 'false'], true) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : null),
            CustomFieldType::Url => is_string($value) && filter_var($value, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $value) ? $value : null,
            CustomFieldType::Select => is_string($value) && in_array($value, $field->options ?? [], true) ? $value : null,
            CustomFieldType::Phone => self::phone($value),
            CustomFieldType::Email => is_string($value) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) ? mb_strtolower(trim($value)) : null,
        };
    }

    /** Digits only, the length a phone number with its country code has. */
    private static function phone(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', (string) $value);

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * A text field just became a phone field: the numbers already stored get
     * the same shape a phone typed from now on gets — digits with the
     * workspace's country code. Without this, "(11) 98765-4321" typed months
     * ago reads as a number in another country and the click writes to the
     * wrong person. A value with no number in it is left as it was typed.
     *
     * Written with the query builder: tidying a stored value is not an edit
     * of the record, so no timestamp moves and no observer runs.
     */
    public static function canonicalizeStoredPhones(CrmCustomField $field): int
    {
        $table = match ($field->entity) {
            'customer' => 'customers',
            'lead' => 'leads',
            default => null,
        };

        if ($table === null) {
            return 0;
        }

        $callingCode = Tenant::find($field->tenant_id)?->market?->phone_country ?: null;
        $changed = 0;

        \Illuminate\Support\Facades\DB::table($table)
            ->where('tenant_id', $field->tenant_id)
            ->whereNotNull('custom_fields')
            ->orderBy('id')
            ->select(['id', 'custom_fields'])
            ->chunkById(500, function ($rows) use ($table, $field, $callingCode, &$changed) {
                foreach ($rows as $row) {
                    $values = json_decode((string) $row->custom_fields, true);
                    $value = is_array($values) ? ($values[$field->key] ?? null) : null;

                    if (! is_scalar($value) || $value === '') {
                        continue;
                    }

                    $phone = self::phone(CustomerService::canonicalPhone((string) $value, $callingCode));

                    if ($phone === null || $phone === $value) {
                        continue;
                    }

                    $values[$field->key] = $phone;
                    \Illuminate\Support\Facades\DB::table($table)->where('id', $row->id)->update(['custom_fields' => json_encode($values)]);
                    $changed++;
                }
            });

        return $changed;
    }
}
