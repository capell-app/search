<?php

declare(strict_types=1);

namespace Capell\Search\Support;

/** Turns stored synonym lists into the comma-separated text the settings field edits, and back. */
final class SynonymText
{
    /**
     * Takes the stored map, or the field's own rows. Older Filament versions empty the field when its first entry is
     * a list, so the caller passes the state from before they do.
     *
     * @return array<array-key, mixed>
     */
    public static function forField(mixed $synonyms): array
    {
        $synonyms = is_array($synonyms) ? $synonyms : [];
        $isRows = $synonyms !== [] && array_is_list($synonyms) && array_all($synonyms, static fn (mixed $row): bool => is_array($row) && array_key_exists('key', $row) && array_key_exists('value', $row));

        return array_map(
            static fn (mixed $phrases): mixed => is_array($phrases) ? implode(', ', array_filter($phrases, is_scalar(...))) : $phrases,
            $isRows ? array_column($synonyms, 'value', 'key') : $synonyms,
        );
    }

    /**
     * An entry whose text was not changed keeps its stored value.
     *
     * @param  array<array-key, mixed>  $stored
     * @return array<array-key, mixed>
     */
    public static function forStorage(mixed $fields, array $stored): array
    {
        $fields = is_array($fields) ? $fields : [];
        $shown = self::forField($stored);

        foreach ($fields as $term => $phrases) {
            if (array_key_exists($term, $shown) && $shown[$term] === $phrases) {
                $fields[$term] = $stored[$term];
            } elseif (is_string($phrases) && str_contains($phrases, ',')) {
                $fields[$term] = self::phrases($phrases);
            }
        }

        return $fields;
    }

    /** @return list<string> */
    public static function phrases(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $text)), static fn (string $phrase): bool => $phrase !== ''));
    }
}
