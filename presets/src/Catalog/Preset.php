<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * One preset as the build prepared it: its words, its file, and what its preview shows.
 *
 * @phpstan-type RuleArray array{field: string, operator: string, values: string, join: string}
 * @phpstan-type ColumnArray array{label: string, group: string}
 * @phpstan-type PresetArray array{id: string, slug: string, kind: string, name: string, category: string, description: string, file: string, json: string, made_with: string, search: string, matches: int|null, marks: int, rules: list<RuleArray>, columns: list<ColumnArray>, empty: list<string>, print?: string}
 */
final readonly class Preset
{
    /**
     * @param string            $id      What the address is looked up by. The name after it may change.
     * @param string            $file    The download's name, as the app's own Export names it.
     * @param string            $json    The file, as the app's own Export writes it.
     * @param string            $madeWith What the file says made it, as a page names it.
     * @param string            $search  Everything the search reads, its Latin letters in lowercase.
     * @param int|null          $matches How many files of the preview's library a filter matches.
     * @param int               $marks   How tall the table of what a style marks is, in pixels.
     * @param list<RuleArray>   $rules   A filter's rules in the app's own words.
     * @param list<ColumnArray> $columns
     * @param list<string>      $empty   The columns the preview's library has no value for.
     * @param Published|null    $published What a preset a person made has beside it, and null for Tabularr's own.
     * @param string            $print   The fingerprint of its drawings as the tree holds them, which their addresses carry,
     *                                   or empty for a preset a person made, whose drawings the host keeps.
     */
    private function __construct(
        public string $id,
        public string $slug,
        public Kind $kind,
        public string $name,
        public string $category,
        public string $description,
        public string $file,
        public string $json,
        public string $madeWith,
        public string $search,
        public ?int $matches,
        public int $marks,
        public array $rules,
        public array $columns,
        public array $empty,
        public ?Published $published = null,
        public string $print = '',
    ) {}

    /**
     * @param PresetArray $data
     */
    public static function fromArray(array $data, ?Published $published = null): self
    {
        return new self(
            $data['id'],
            $data['slug'],
            Kind::from($data['kind']),
            $data['name'],
            $data['category'],
            $data['description'],
            $data['file'],
            $data['json'],
            $data['made_with'],
            $data['search'],
            $data['matches'],
            $data['marks'],
            $data['rules'],
            $data['columns'],
            $data['empty'],
            $published,
            $data['print'] ?? '',
        );
    }

    /** The address of its page on this host. */
    public function url(): string
    {
        return '/p/' . $this->id . '/' . $this->slug;
    }

    /** The address of its file on this host. */
    public function fileUrl(): string
    {
        return '/p/' . $this->id . '/' . $this->file;
    }

    /** The address of an approved version's file on this host. */
    public function versionUrl(int $number): string
    {
        return '/p/' . $this->id . '/' . $number . '.json';
    }

    /**
     * The address of one of its drawings, without the theme. It carries the drawings' fingerprint where
     * there is one, so a browser keeps the drawing until the tree draws it anew.
     */
    public function previewUrl(Drawing $drawing): string
    {
        return '/preview/' . $this->id . '/' . ($this->print === '' ? '' : $this->print . '/') . $drawing->value;
    }

    public function cardUrl(): string
    {
        return $this->previewUrl(Drawing::Card);
    }

    public function tableUrl(): string
    {
        return $this->previewUrl(Drawing::Table);
    }

    public function marksUrl(): string
    {
        return $this->previewUrl(Drawing::Marks);
    }
}
