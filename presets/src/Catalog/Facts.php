<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * What a page says of a preset that was drawn on the host: its columns, its rules, and what its preview
 * shows. Whatever is not of its form is left out. Whom a sent file said it is by is shown to its sender and the
 * reviewer alone.
 *
 * @phpstan-import-type RuleArray from Preset
 * @phpstan-import-type ColumnArray from Preset
 */
final readonly class Facts
{
    /**
     * @param int|null          $matches How many files of the preview's library a filter matches.
     * @param int               $marks   How tall the table of what a style marks is, in pixels.
     * @param list<RuleArray>   $rules   A filter's rules in the app's own words.
     * @param list<ColumnArray> $columns
     * @param list<string>      $empty   The columns the preview's library has no value for.
     * @param list<string>      $fields  The names of fields and columns a search finds it by.
     * @param string            $saidBy  The author the file named when it was sent, which nobody checked, or empty.
     * @param string            $saidLicense The license it named with them, or empty.
     */
    private function __construct(
        public ?int $matches,
        public int $marks,
        public array $rules,
        public array $columns,
        public array $empty,
        public array $fields,
        public string $saidBy,
        public string $saidLicense,
    ) {}

    /** A file's own words, so that a sentence among them does not read as the website's. */
    public static function quoted(string $text): string
    {
        return '“' . str_replace(['“', '”'], '"', $text) . '”';
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 16);

        return self::fromArray(is_array($data) ? $data : []);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $matches = $data['matches'] ?? null;
        $marks   = $data['marks'] ?? null;
        $rules   = [];
        foreach (self::rows($data['rules'] ?? null) as $row) {
            $rules[] = ['field' => self::text($row, 'field'), 'operator' => self::text($row, 'operator'), 'values' => self::text($row, 'values'), 'join' => self::text($row, 'join')];
        }
        $columns = [];
        foreach (self::rows($data['columns'] ?? null) as $row) {
            $columns[] = ['label' => self::text($row, 'label'), 'group' => self::text($row, 'group')];
        }

        return new self(is_int($matches) ? max(0, $matches) : null, is_int($marks) ? max(0, $marks) : 0, $rules, $columns, self::texts($data['empty'] ?? null), self::texts($data['fields'] ?? null), self::text($data, 'said_by'), self::text($data, 'said_license'));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_array(...)));
    }

    /**
     * @return list<string>
     */
    private static function texts(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_string(...)));
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        return is_string($row[$key] ?? null) ? $row[$key] : '';
    }
}
