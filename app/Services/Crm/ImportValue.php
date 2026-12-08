<?php

namespace App\Services\Crm;

use App\Enums\Crm\CustomFieldType;
use App\Models\CrmCustomField;
use Illuminate\Support\Str;

/**
 * A spreadsheet cell, read the way the people who typed it meant it, for a
 * custom field — and the kind of field a column looks like, for creating one
 * from the import screen.
 *
 * Spreadsheets are written in the workspace's language: 25/12/1990, "Sim",
 * 1.234,56. CustomFields::normalize() only takes the stored shapes (ISO dates,
 * true/false, a plain number), so without this a column of birthdays typed
 * the Brazilian way would be thrown out row by row. Only a value that turns
 * into the stored shape unambiguously is rewritten; anything else is passed on
 * as it was and refused there, with a note on the row.
 */
final class ImportValue
{
    /** Kinds tried when guessing, in order: the narrowest first. */
    private const GUESS_ORDER = [CustomFieldType::Boolean, CustomFieldType::Date, CustomFieldType::Number, CustomFieldType::Url, CustomFieldType::Email];

    /** A column becomes a choice when it repeats a few short values. */
    private const MAX_CHOICES = 12;

    private const TRUE_WORDS = ['true', 'sim', 's', 'yes', 'y', 'ya', 'x', 'verdadeiro'];

    private const FALSE_WORDS = ['false', 'nao', 'n', 'no', 'tidak', 'falso'];

    /** The value to hand to CustomFields::normalize() for this field. */
    public static function coerce(CrmCustomField $field, string $value): mixed
    {
        $value = trim($value);

        return match ($field->type) {
            CustomFieldType::Number => self::number($value),
            CustomFieldType::Date => self::date($value),
            CustomFieldType::Boolean => self::boolean($value),
            CustomFieldType::Url => preg_match('/^www\./i', $value) ? 'https://'.$value : $value,
            CustomFieldType::Select => self::choice($value, $field->options ?? []),
            default => $value,
        };
    }

    /**
     * The field a column of values looks like: a type, and the choices when
     * it is a choice. Text when nothing narrower fits every value.
     *
     * @param  iterable<int, string|null>  $values
     * @return array{type: string, options: list<string>}
     */
    public static function guess(iterable $values): array
    {
        $values = collect($values)->map(fn ($value) => trim((string) $value))->filter(fn ($value) => $value !== '')->values();

        if ($values->isEmpty()) {
            return ['type' => CustomFieldType::Text->value, 'options' => []];
        }

        foreach (self::GUESS_ORDER as $type) {
            if (! self::fitsAsGuess($type, $values->all())) {
                continue;
            }

            $field = new CrmCustomField(['type' => $type]);

            if ($values->every(fn ($value) => CustomFields::normalize($field, self::coerce($field, $value)) !== null)) {
                return ['type' => $type->value, 'options' => []];
            }
        }

        $distinct = $values->unique(fn ($value) => self::fold($value))->values();

        if ($distinct->count() >= 2
            && $distinct->count() <= self::MAX_CHOICES
            && $values->count() >= $distinct->count() * 2
            && $distinct->every(fn ($value) => mb_strlen($value) <= 100)) {
            return ['type' => CustomFieldType::Select->value, 'options' => $distinct->all()];
        }

        return ['type' => CustomFieldType::Text->value, 'options' => []];
    }

    /**
     * Guards on top of "every value fits": a guess that converts the column
     * would lose something a person typed on purpose.
     *
     * @param  list<string>  $values
     */
    private static function fitsAsGuess(CustomFieldType $type, array $values): bool
    {
        return match ($type) {
            // 0 and 1 also fit a number; a yes/no column says so in words.
            CustomFieldType::Boolean => ! collect($values)->every(fn ($value) => ctype_digit($value)),
            // Zip codes, document numbers and long ids are not quantities: a
            // number field would drop their leading zeros.
            CustomFieldType::Number => collect($values)->every(fn ($value) => ! preg_match('/^-?0\d/', $value) && strlen(preg_replace('/\D/', '', $value)) <= 15),
            default => true,
        };
    }

    private static function number(string $value): string
    {
        $plain = str_replace(' ', '', $value);

        return match (true) {
            // 1.234,56 — and 1.234 without a decimal part, the way pt-BR and id write thousands
            (bool) preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $plain) => str_replace(',', '.', str_replace('.', '', $plain)),
            // 12,5
            (bool) preg_match('/^-?\d+,\d+$/', $plain) => str_replace(',', '.', $plain),
            // 1,234.56
            (bool) preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $plain) => str_replace(',', '', $plain),
            default => $plain,
        };
    }

    /** Day first (25/12/1990), as both markets write it; a two-digit year is left alone. */
    private static function date(string $value): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/', $value, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }

        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $value, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        if (preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})$#', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }

        return $value;
    }

    private static function boolean(string $value): mixed
    {
        $word = self::fold($value);

        return match (true) {
            in_array($word, self::TRUE_WORDS, true) => true,
            in_array($word, self::FALSE_WORDS, true) => false,
            default => $value,
        };
    }

    /** @param  list<string>  $options */
    private static function choice(string $value, array $options): string
    {
        foreach ($options as $option) {
            if (self::fold($option) === self::fold($value)) {
                return $option;
            }
        }

        return $value;
    }

    private static function fold(string $value): string
    {
        return Str::lower(Str::ascii(trim($value)));
    }
}
