<?php

namespace App\Services\Prospecting;

use Illuminate\Support\Str;

/**
 * The three vocabularies a search is written in, shipped as files in
 * resources/data/prospecting:
 *
 *  - cnae.json — IBGE's CNAE 2.3 subclasses (the activity a company declared
 *    to the Receita), from servicodados.ibge.gov.br/api/v2/cnae/subclasses;
 *  - municipalities.json — IBGE's municipalities with their 7-digit code,
 *    which is what CNPJá filters on;
 *  - overture_categories.json — Overture's place taxonomy (taxonomy.csv of
 *    release 2026-10-21.0). Its names are English, so every entry carries a
 *    Brazilian Portuguese `name_pt` written once by hand: people search in the
 *    language they speak, and "padaria" has to find `bakery`. Searching
 *    matches both names, accents ignored.
 *
 * Files rather than live calls because none of them changes more than once a
 * year, and a picker that waits on IBGE for every keystroke is a picker that
 * breaks when IBGE does.
 */
class ProspectingCatalog
{
    /** @var array<string, list<array<string, mixed>>> */
    private static array $loaded = [];

    /** @return list<array{id: string, name: string}> */
    public static function cnaes(): array
    {
        return self::load('cnae');
    }

    /** @return list<array{id: int, name: string, uf: string}> */
    public static function municipalities(): array
    {
        return self::load('municipalities');
    }

    /** @return list<array{id: string, name: string, name_pt: string, path: list<string>}> */
    public static function categories(): array
    {
        return self::load('overture_categories');
    }

    /** @return array{id: int, name: string, uf: string}|null */
    public static function municipality(int $id): ?array
    {
        foreach (self::municipalities() as $municipality) {
            if ($municipality['id'] === $id) {
                return $municipality;
            }
        }

        return null;
    }

    public static function isCnae(string $id): bool
    {
        return in_array($id, array_column(self::cnaes(), 'id'), true);
    }

    public static function isCategory(string $id): bool
    {
        return in_array($id, array_column(self::categories(), 'id'), true);
    }

    public static function cnaeName(string $id): ?string
    {
        foreach (self::cnaes() as $cnae) {
            if ($cnae['id'] === $id) {
                return $cnae['name'];
            }
        }

        return null;
    }

    /**
     * The category's name in Portuguese — prospecting searches Brazilian
     * cities, and these names end up on prospects and CRM companies the team
     * reads. The English name stays the fallback for an id with no translation.
     */
    public static function categoryName(string $id): ?string
    {
        foreach (self::categories() as $category) {
            if ($category['id'] === $id) {
                return $category['name_pt'] ?? $category['name'];
            }
        }

        return null;
    }

    /**
     * Rows whose text contains every word of the query, accents and case
     * ignored. A number matches a code's start (typing "4751" finds the CNAE).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    public static function search(array $rows, string $query, array $fields, int $limit = 30): array
    {
        $words = array_values(array_filter(explode(' ', self::fold($query))));

        if ($words === []) {
            return array_slice($rows, 0, $limit);
        }

        // Names that start with what was typed come first: "pad" should
        // offer Padaria before "Equipamentos para padarias".
        $first = [];
        $rest = [];

        foreach ($rows as $row) {
            $texts = array_map(
                fn (string $field) => self::fold(is_array($row[$field] ?? null) ? implode(' ', $row[$field]) : (string) ($row[$field] ?? '')),
                $fields,
            );
            $haystack = implode(' ', $texts);

            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    continue 2;
                }
            }

            $starts = false;
            foreach ($texts as $text) {
                if (str_starts_with($text, $words[0])) {
                    $starts = true;
                    break;
                }
            }

            if ($starts) {
                $first[] = $row;
            } else {
                $rest[] = $row;
            }

            if (count($first) >= $limit) {
                break;
            }
        }

        $found = array_slice([...$first, ...$rest], 0, $limit);

        return $found;
    }

    public static function fold(string $text): string
    {
        $text = Str::lower(Str::ascii($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }

    /** @return list<array<string, mixed>> */
    private static function load(string $name): array
    {
        return self::$loaded[$name] ??= json_decode(
            (string) file_get_contents(resource_path("data/prospecting/{$name}.json")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
